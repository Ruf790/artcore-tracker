<?php
declare(strict_types=1);

/**
 * Парсер BBCode трекера.
 *
 * Текст один раз разбивается на токены, для тегов находятся пары, и из них строится
 * страница. Поэтому вложенность в HTML всегда верная, а сообщение не может пропасть.
 *
 * HTML не поддерживается: всё, что ввёл пользователь, экранируется. Опция allow_html
 * принимается, но ничего не делает.
 *
 *   $parser = new postParser;
 *   $html   = $parser->parse_message($text, $options);
 *
 * Опции: allow_mycode, allow_smilies, allow_imgcode, allow_videocode, allow_auto_url (по
 * умолчанию да), nl2br (по умолчанию да), me_username, shorten_urls (по
 * умолчанию да), nofollow_on, highlight.
 *
 * Правила для кривых сообщений:
 *   - тег без пары остаётся обычным текстом; незакрытый [list] закрывается сам;
 *   - перекрёстные теги ([b][i][/b][/i]) закрываются и открываются заново;
 *   - тег с неверным значением ([color=1;2], [img]javascript:…[/img]) остаётся текстом;
 *   - у ссылки с запрещённым протоколом остаётся только текст.
 */
class postParser
{
    /** Превращать (c) (r) (tm) в © ® ™. false — оставлять как написано. */
    private const TYPOGRAPHY = true;

    /** Протоколы, на которые можно ссылаться. */
    private const URL_SCHEMES = ['http', 'https', 'ftp', 'mailto', 'magnet'];

    /** Глубже теги не показываются (их содержимое остаётся). */
    private const MAX_BLOCK_DEPTH  = 40;
    private const MAX_INLINE_DEPTH = 40;
    /** Сколько раз за сообщение перекрёстный тег можно открыть заново. */
    private const MAX_REOPEN = 500;

    /** Блочные теги: пары для них ищутся первыми. */
    private const BLOCK = [
        'quote' => 1, 'spoiler' => 1, 'list' => 1, 'table' => 1, 'tr' => 1, 'td' => 1,
        'align' => 1, 'left' => 1, 'center' => 1, 'right' => 1,
    ];
    /** Теги, содержимое которых не разбирается. */
    private const RAW = ['code' => 1, 'php' => 1, 'nfo' => 1, 'img' => 1, 'video' => 1];
    private const VOID = ['hr' => 1, 'torrent' => 1];

    private const TAG_REGEX = '~\[(/?)(b|i|u|s|color|size|font|align|left|center|right|quote|spoiler|list|table|tr|td|hr|url|email|img|video|code|php|nfo|torrent)'
        . '((?:=(?:"[^"\r\n]{0,500}"[^\]\r\n]{0,200}|[^\]\r\n]{0,3000})|[ ][^\]\r\n]{0,60}))?\]|\[(\*)\]|\x01(/?)(me|slap)\x02~i';

    /** Символы, которые в адресах заменяются на %XX. */
    private const URL_ENTITIES = [
        '$' => '%24', '^' => '%5E', '`' => '%60', '[' => '%5B', ']' => '%5D', '{' => '%7B', '}' => '%7D',
        '"' => '%22', '<' => '%3C', '>' => '%3E', ' ' => '%20', '\\' => '%5C',
    ];

    public array $options = [];

    private array  $torrent_cache = [];
    /** @var array{regex: string, img: array<string,string>}|null */
    private static ?array  $smilies  = null;
    private static ?string $page_id  = null;
    private static int     $spoilers = 0;

    /** Слова для подсветки: регулярка => замена. */
    private array $highlight = [];

    // Состояние одного разбора
    private array $tokens  = [];
    private array $frames  = [];
    private int   $skip_nl = 0;
    private int   $reopened = 0;
    private bool  $floated = false;

    // ═════════════════════════════════════════════════════════════════════════
    //  Публичные методы
    // ═════════════════════════════════════════════════════════════════════════

    /** Сообщение → безопасный HTML. */
    public function parse_message(string $message, array $options = []): string
    {
        $this->options = $options;
        $this->floated = false;

        $message = $this->clean($message);

        $this->highlight = [];
        if (!empty($options['highlight']) && function_exists('build_highlight_array')) {
            $this->highlight = (array)build_highlight_array($options['highlight']);
        }

        if (!empty($options['me_username'])) {
            // «/me пьёт чай» с начала строки. \x01 и \x02 в сообщении быть не могут: clean() их убрал.
            $message = preg_replace('~^/(me|slap) ([^\n]*)~im', "\x01$1\x02$2\x01/$1\x02", $message) ?? $message;
        }

        if (!empty($options['allow_mycode'])) {
            $this->tokenize($message);
            $this->pair();
            $this->load_torrents($this->torrent_ids());
            $html = $this->render();
        } else {
            $html = $this->render_plain($message);
        }

        if ($this->floated) {
            $html .= '<br class="clear" />';
        }
        $this->tokens = $this->frames = [];

        return $html;
    }

    /** Сообщение → простой текст (письма, выдержки, подсчёт длины). HTML здесь не экранируется. */
    public function text_parse_message(string $message, array $options = []): string
    {
        $this->options = $options;
        $message = $this->clean($message);
        $signature = !empty($options['signature_parse']);

        $this->tokenize($message);
        $this->pair();

        $out   = [''];      // буферы: цитаты и ссылки собираются отдельно
        $stack = [];
        foreach ($this->tokens as $i => $t) {
            $last = count($out) - 1;
            switch ($t['type']) {
                case 'text':
                    $out[$last] .= $t['raw'];
                    break;
                case 'item':
                    $out[$last] = rtrim($out[$last], " \t") . '- ';
                    break;
                case 'void':
                    $out[$last] .= $t['name'] === 'hr' ? "\n---\n" : $t['raw'];
                    break;
                case 'raw':
                    $out[$last] .= in_array($t['name'], ['code', 'php', 'nfo'], true) && !$signature
                        ? "\n--\n" . trim($t['body'], "\n") . "\n--\n"
                        : trim($t['body']);
                    break;
                case 'open':
                    if (in_array($t['name'], ['quote', 'url'], true)) {
                        $stack[$i] = $last + 1;
                        $out[]     = '';
                    }
                    break;
                case 'close':
                    $open = $t['pair'];
                    if (!isset($stack[$open])) break;
                    // Всё, что открыто внутри и не закрыто, просто приклеивается
                    while (count($out) - 1 > $stack[$open]) {
                        $tail = array_pop($out);
                        $out[count($out) - 1] .= $tail;
                    }
                    $body = array_pop($out);
                    unset($stack[$open]);
                    $o    = $this->tokens[$open];
                    if ($o['name'] === 'url') {
                        $body = ($o['value'] === null || trim($body) === $o['value']) ? $body : $body . ' (' . $o['value'] . ')';
                    } elseif (!$signature) {
                        $who  = $o['value']['name'] ?? '';
                        $body = "\n" . ($who !== '' ? $who . ' Wrote:' : 'Quote:') . "\n--\n" . trim($body) . "\n--\n";
                    }
                    $out[count($out) - 1] .= $body;
                    break;
            }
        }
        $text = implode('', $out);
        $this->tokens = [];

        $text = preg_replace('~\[attachment=\d+\]~i', '', $text) ?? $text;
        if (!empty($options['me_username'])) {
            $who  = str_replace(['\\', '$'], ['\\\\', '\\$'], (string)$options['me_username']);
            $text = preg_replace('~^/me ([^\n]*)~im', "* {$who} \$1", $text) ?? $text;
            $text = preg_replace('~^/slap ([^\n]*)~im', "* {$who} slaps \$1 around a bit with a large trout", $text) ?? $text;
        }

        return $text;
    }

    /**
     * Загружает карточки [torrent=ID] заранее. Когда на странице много сообщений, им
     * передают все ID сразу, и вместо запроса на каждое сообщение получается один.
     */
    public function primeTorrentEmbedCache(array $ids): void
    {
        $this->load_torrents($ids);
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Разбор на токены
    // ═════════════════════════════════════════════════════════════════════════

    /** Единые переводы строк, верный UTF-8, без управляющих символов. */
    private function clean(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", mb_scrub($s, 'UTF-8'));
        return preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F]~', '', $s) ?? '';
    }

    /**
     * Токен: type — text | open | close | void | raw | item; name — имя тега; raw — как в
     * сообщении; value — разобранное значение; body — содержимое для raw; pair — номер пары.
     */
    private function tokenize(string $s): void
    {
        $this->tokens = [];
        preg_match_all(self::TAG_REGEX, $s, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        $pos     = 0;
        $no_end  = [];   // для этих тегов закрывающего дальше уже нет
        foreach ($tags as $m) {
            [$raw, $at] = $m[0];
            if ($at < $pos) continue;                     // внутри [code] и других raw-тегов
            $end = $at + strlen($raw);

            if (isset($m[4][0])) {
                $token = ['type' => 'item', 'name' => '*', 'raw' => $raw];
            } elseif (isset($m[6][0])) {
                $token = ['type' => $m[5][0] === '/' ? 'close' : 'open', 'name' => strtolower($m[6][0]), 'raw' => $raw, 'value' => null];
            } else {
                $name  = strtolower($m[2][0]);
                $param = $m[3][0] ?? null;
                if ($m[1][0] === '/') {
                    if ($param !== null) continue;
                    $token = ['type' => 'close', 'name' => $name, 'raw' => $raw];
                } else {
                    // [url]адрес[/url] и [email]адрес[/email] читаются целиком, как и [img], [code]…
                    $body = null;
                    if (isset(self::RAW[$name]) || ($param === null && ($name === 'url' || $name === 'email'))) {
                        $stop = isset($no_end[$name]) ? false : stripos($s, "[/{$name}]", $end);
                        if ($stop === false) {
                            $no_end[$name] = true;
                            continue;
                        }
                        $body = substr($s, $end, $stop - $end);
                    }
                    $token = $this->read_tag($name, $param, $body, $raw);
                    if ($token === null) continue;        // неверное значение — остаётся текстом
                    if ($token['type'] === 'raw' || ($body !== null && $token['type'] === 'text')) {
                        $end = $stop + strlen($name) + 3;
                    }
                }
            }

            if ($at > $pos) {
                $this->tokens[] = ['type' => 'text', 'name' => '', 'raw' => substr($s, $pos, $at - $pos)];
            }
            $this->tokens[] = $token;
            $pos = $end;
        }
        if ($pos < strlen($s)) {
            $this->tokens[] = ['type' => 'text', 'name' => '', 'raw' => substr($s, $pos)];
        }
    }

    /** Проверяет значение тега. null — тег неверный. */
    private function read_tag(string $name, ?string $param, ?string $body, string $raw): ?array
    {
        $value = null;
        if ($param !== null) {
            if ($param[0] === ' ') {
                if ($name !== 'img') return null;
                $value = $param;
            } else {
                $value = trim(substr($param, 1));
            }
        }
        $open = static fn(mixed $v = null): array => ['type' => 'open', 'name' => $name, 'raw' => $raw, 'value' => $v];

        switch ($name) {
            case 'b': case 'i': case 'u': case 's':
            case 'left': case 'center': case 'right':
            case 'spoiler': case 'table': case 'tr': case 'td':
                return $value === null ? $open() : null;

            case 'color':
                if ($value === null || !preg_match('~^(?:[a-z]{3,25}|#?[0-9a-f]{3}|#?[0-9a-f]{6})$~i', $value)) return null;
                return $open(preg_match('~^(?:[0-9a-f]{3}|[0-9a-f]{6})$~i', $value) && !in_array(strtolower($value), ['red', 'tan'], true) ? '#' . $value : $value);

            case 'size':
                if ($value === null) return null;
                if (preg_match('~^(?:xx-small|x-small|small|medium|large|x-large|xx-large)$~i', $value)) return $open(strtolower($value));
                return preg_match('~^[+-]?\d{1,4}$~', $value) ? $open(max(1, min(50, (int)$value)) . 'pt') : null;

            case 'font':
                $value = trim((string)$value, "\"' ");
                return preg_match('~^[a-z0-9 ,\-_\'"]{1,100}$~i', $value) ? $open(str_replace('"', "'", $value)) : null;

            case 'align':
                return in_array(strtolower((string)$value), ['left', 'center', 'right', 'justify'], true) ? $open(strtolower($value)) : null;

            case 'list':
                return $value === null || in_array($value, ['a', 'A', 'i', 'I', '1'], true) ? $open($value) : null;

            case 'quote':
                return $open($value === null ? null : $this->read_quote($value));

            case 'hr':
                return $value === null ? ['type' => 'void', 'name' => 'hr', 'raw' => $raw, 'value' => null] : null;

            case 'torrent':
                return ctype_digit((string)$value) && (int)$value > 0 && strlen($value) < 11
                    ? ['type' => 'void', 'name' => 'torrent', 'raw' => $raw, 'value' => (int)$value] : null;

            case 'url':
                if ($body === null) {
                    return $value === '' ? null : $open($this->safe_url(trim($value, "\"'")));
                }
                $url = str_contains($body, "\n") || str_contains($body, '[/') ? null : $this->safe_url($body);
                // Не адрес: остаётся содержимое, теги внутри разбираются как обычно
                return $url === null ? $open(null) : ['type' => 'raw', 'name' => 'url', 'raw' => $raw, 'value' => $url, 'body' => trim($body)];

            case 'email':
                $mail = trim($body ?? trim((string)$value, "\"'"));
                if (!preg_match('~^[\w.+-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:\?[^\r\n"<>]*)?$~i', $mail)) return null;
                return $body === null ? $open($mail) : ['type' => 'raw', 'name' => 'email', 'raw' => $raw, 'value' => $mail, 'body' => $mail];

            case 'img':
                if (!preg_match('~^(?:([1-9]\d{0,3})x([1-9]\d{0,3}))?(?:\s*align=(left|right))?$~i', trim((string)$value), $m, PREG_UNMATCHED_AS_NULL)) return null;
                $src = trim(str_replace("\n", '', $body));
                if (!preg_match('~^https?://[^\s<>"\'][^<>"\']*$~i', $src) || str_contains($src, '[')) return null;
                return ['type' => 'raw', 'name' => 'img', 'raw' => $raw, 'body' => $src,
                        'value' => ['w' => (int)$m[1], 'h' => (int)$m[2], 'align' => strtolower((string)$m[3])]];

            case 'video':
                $src = trim($body);
                // Старый редактор вставлял один ID ролика: [video=youtube]dQw4w9WgXcQ[/video]
                if (strtolower((string)$value) === 'youtube' && preg_match('~^([\w-]{11})(?:[?&#][^\s<>"\'\[]*)?$~D', $src, $m)) {
                    $src = 'https://www.youtube.com/watch?v=' . $m[1];
                }
                if (!preg_match('~^https?://[^\s<>"\'\[]+$~i', $src)) return null;
                return ['type' => 'raw', 'name' => 'video', 'raw' => $raw, 'body' => $src, 'value' => strtolower((string)$value)];

            case 'code': case 'php': case 'nfo':
                if ($value !== null) return null;
                // Метки /me внутри кода возвращаются в исходный вид
                $body = preg_replace(['~\x01/(?:me|slap)\x02~i', '~\x01(me|slap)\x02~i'], ['', '/$1 '], $body) ?? $body;
                return ['type' => 'raw', 'name' => $name, 'raw' => $raw, 'value' => null, 'body' => $body];
        }
        return null;
    }

    /** «"Имя" pid='1' dateline='2'» → имя, номер поста, время. */
    private function read_quote(string $value): array
    {
        $q = ['name' => '', 'pid' => 0, 'time' => 0];
        $value = preg_replace_callback('~\s*\b(pid|dateline)=(?:["\']|&quot;)?(\d{1,11})(?:["\']|&quot;)?~i', static function (array $m) use (&$q): string {
            $q[strtolower($m[1]) === 'pid' ? 'pid' : 'time'] = (int)$m[2];
            return '';
        }, $value) ?? $value;
        $value = trim($value);
        if (preg_match('~^(["\']|&quot;)(.*)\1$~s', $value, $m)) {
            $value = $m[2];
        }
        $q['name'] = trim($value);
        return $q;
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Пары тегов
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Находит пару каждому тегу. После этого у открывающего тега есть флаг state:
     * ok — пара есть, text — показать как текст, drop — скрыть сам тег.
     */
    private function pair(): void
    {
        $T = &$this->tokens;

        // 1. Блочные теги: они всегда вложены друг в друга правильно
        $open = [];
        $cnt  = [];
        foreach ($T as $i => &$t) {
            if (($t['type'] !== 'open' && $t['type'] !== 'close') || !isset(self::BLOCK[$t['name']])) continue;
            $n = $t['name'];
            if ($t['type'] === 'open') {
                $t['state'] = 'text';
                $open[]     = $i;
                $cnt[$n]    = ($cnt[$n] ?? 0) + 1;
                continue;
            }
            if (empty($cnt[$n])) { $t['type'] = 'text'; continue; }
            do {
                $j = array_pop($open);
                $cnt[$T[$j]['name']]--;
                if ($T[$j]['name'] === $n) break;
                if ($T[$j]['name'] === 'list') { $T[$j]['state'] = 'ok'; $T[$j]['until'] = $i; }
            } while (true);
            $T[$j]['state'] = 'ok';
            $T[$j]['pair']  = $i;
            $t['pair']      = $j;
        }
        unset($t);
        foreach ($open as $j) {
            if ($T[$j]['name'] === 'list') $T[$j]['state'] = 'ok';   // незакрытый список — до конца
        }

        // 2. Слишком глубокие блоки скрываются, содержимое остаётся
        $depth = 0;
        $deep  = [];
        foreach ($T as $i => &$t) {
            if (!isset(self::BLOCK[$t['name']])) continue;
            if ($t['type'] === 'open' && $t['state'] === 'ok') {
                if (++$depth > self::MAX_BLOCK_DEPTH) { $t['state'] = 'drop'; $deep[$i] = true; }
            } elseif ($t['type'] === 'close') {
                $depth = max(0, $depth - 1);
                if (isset($deep[$t['pair']])) $t['type'] = 'drop';
            }
        }
        unset($t);

        // 3. Остальные теги: пара ищется внутри своего блока, затем снаружи
        $scopes  = [[]];
        $total   = [];
        $crossed = [];
        foreach ($T as $i => &$t) {
            $n = $t['name'];
            if ($t['type'] === 'open') {
                if (isset(self::BLOCK[$n])) {
                    if ($t['state'] === 'ok' && isset($t['pair'])) $scopes[] = [];
                    continue;
                }
                $t['state'] = 'text';
                $scopes[count($scopes) - 1][$n][] = $i;
                $total[$n] = ($total[$n] ?? 0) + 1;
            } elseif ($t['type'] === 'close') {
                if (isset(self::BLOCK[$n])) {
                    // Блок кончился: незакрытое внутри него ждёт — вдруг пара найдётся дальше
                    foreach (array_pop($scopes) ?? [] as $name => $left) {
                        $total[$name] -= count($left);
                        foreach ($left as $j) $crossed[$name][] = $j;
                    }
                    if (!$scopes) $scopes = [[]];
                    continue;
                }
                $top = count($scopes) - 1;
                if (!empty($scopes[$top][$n])) {
                    $j = array_pop($scopes[$top][$n]);
                    $total[$n]--;
                    $T[$j]['state'] = 'ok';
                    $T[$j]['pair']  = $i;
                    $t['pair']      = $j;
                } elseif (!empty($total[$n])) {
                    // Открыт снаружи блока, закрыт внутри: действует до конца блока
                    for ($k = $top - 1; empty($scopes[$k][$n]); $k--);
                    $j = array_pop($scopes[$k][$n]);
                    $total[$n]--;
                    $T[$j]['state'] = 'ok';
                    $T[$j]['late']  = $k;
                    $t['type']      = 'drop';
                } elseif (!empty($crossed[$n])) {
                    // Открыт внутри блока, закрыт после него: закроется вместе с блоком
                    $T[array_pop($crossed[$n])]['state'] = 'ok';
                    $t['type'] = 'drop';
                } else {
                    $t['type'] = 'text';
                }
            }
        }
        unset($t);

        foreach ($T as &$t) {
            if ($t['type'] === 'open' && $t['state'] !== 'ok') {
                $t['type'] = $t['state'];
            }
            // Непарная метка /me — это снова «/me »
            if ($t['type'] === 'text' && $t['raw'] !== '' && $t['raw'][0] === "\x01") {
                $t['raw'] = str_contains($t['raw'], '/') ? '' : '/' . $t['name'] . ' ';
            }
        }
        unset($t);
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Построение HTML
    // ═════════════════════════════════════════════════════════════════════════

    private function render(): string
    {
        $this->frames   = [$this->frame('root')];
        $this->skip_nl  = 0;
        $this->reopened = 0;
        $level = 0;                     // вложенность блоков, для late

        foreach ($this->tokens as $i => $t) {
            switch ($t['type']) {
                case 'text':
                    $this->text($t['raw']);
                    break;

                case 'item':
                    $this->item();
                    break;

                case 'void':
                    $this->flow();
                    if ($t['name'] === 'hr') {
                        $this->out('<hr class="mycode_hr" />', 1);
                    } else {
                        $this->out($this->in_link() ? $this->escape($t['raw']) : $this->torrent_card($t['value']));
                    }
                    break;

                case 'raw':
                    $this->flow();
                    $this->raw($t);
                    break;

                case 'open':
                    if (isset(self::BLOCK[$t['name']])) {
                        if (isset($t['pair'])) $level++;
                        $this->open_block($i, $t);
                    } else {
                        $this->flow();
                        if (count($this->frames) < self::MAX_BLOCK_DEPTH * 3 + self::MAX_INLINE_DEPTH) {
                            $this->frames[] = $this->frame($t['name'], $t['value'], $i, $t['late'] ?? null);
                        }
                    }
                    break;

                case 'close':
                    if (isset(self::BLOCK[$t['name']])) {
                        $level--;
                        $this->close_block($t['pair']);
                        // Теги, которые внутри этого блока «закрыли» снаружи открытый тег
                        for ($k = count($this->frames) - 1; $k > 0; $k--) {
                            if (isset($this->frames[$k]) && $this->frames[$k]['late'] === $level) {
                                $this->close_inline($this->frames[$k]['id']);
                            }
                            if (isset(self::BLOCK[$this->frames[$k]['tag'] ?? ''])) break;
                        }
                    } else {
                        $this->close_inline($t['pair']);
                    }
                    break;
            }
        }
        while (count($this->frames) > 1) $this->pop();

        return $this->trim_br($this->frames[0]['html'], false);
    }

    private function frame(string $tag, mixed $value = null, int $id = -1, ?int $late = null): array
    {
        return ['tag' => $tag, 'value' => $value, 'id' => $id, 'late' => $late, 'html' => '', 'auto' => false];
    }

    /** Добавляет готовый HTML. $skip — сколько следующих переводов строки не показывать. */
    private function out(string $html, int $skip = 0): void
    {
        if ($html === '') return;
        $this->frames[count($this->frames) - 1]['html'] .= $html;
        $this->skip_nl = $skip;
    }

    private function top(): string
    {
        return $this->frames[count($this->frames) - 1]['tag'];
    }

    /** Внутри ссылки? Ссылка в ссылке — неверный HTML. */
    private function in_link(): bool
    {
        foreach ($this->frames as $f) {
            if ($f['value'] !== null && ($f['tag'] === 'url' || $f['tag'] === 'email')) return true;
        }
        return false;
    }

    /** Содержимое прямо в [table], [tr] или [list] получает свою ячейку или пункт. */
    private function flow(): void
    {
        foreach (['table' => 'tr', 'tr' => 'td', 'list' => 'li'] as $parent => $child) {
            if ($this->top() === $parent) {
                $f = $this->frame($child);
                $f['auto'] = true;
                $this->frames[] = $f;
            }
        }
    }

    private function text(string $raw): void
    {
        if ($raw === '') return;
        if ($this->skip_nl > 0) {
            $raw = preg_replace('~^(?:[ \t]*\n){1,' . $this->skip_nl . '}~', '', $raw) ?? $raw;
        }
        if (trim($raw) === '' && in_array($this->top(), ['table', 'tr', 'list'], true)) return;
        if ($raw === '') return;
        $this->flow();
        $this->out($this->format_text($raw, $this->in_link()));
    }

    private function open_block(int $i, array $t): void
    {
        $name = $t['name'];
        if ($name === 'tr' || $name === 'td') {
            // Автоматическая ячейка кончается там, где начинается настоящая
            while (end($this->frames)['auto'] && $this->top() !== $name && $this->top() !== 'li') $this->pop();
            if ($name === 'tr' && $this->top() === 'tr' && end($this->frames)['auto']) $this->pop();
            if ($name === 'td' && $this->top() === 'td' && end($this->frames)['auto']) $this->pop();
            if ($this->top() !== ($name === 'tr' ? 'table' : 'tr')) return;   // не на своём месте
        } else {
            $this->flow();
        }
        $this->frames[] = $this->frame($name, $t['value'], $i);
        $this->skip_nl  = $name === 'quote' ? 99 : 1;
    }

    private function close_block(int $id): void
    {
        for ($k = count($this->frames) - 1; $k > 0 && $this->frames[$k]['id'] !== $id; $k--);
        if ($k === 0) return;
        while (count($this->frames) > $k) $this->pop();
    }

    /** Закрывает строчный тег. Те, что открыты внутри него, открываются заново после. */
    private function close_inline(int $id): void
    {
        for ($k = count($this->frames) - 1; $k > 0 && $this->frames[$k]['id'] !== $id; $k--) {
            if (isset(self::BLOCK[$this->frames[$k]['tag']]) || $this->frames[$k]['tag'] === 'li') return;
        }
        if ($k === 0) return;
        $again = array_slice($this->frames, $k + 1);
        while (count($this->frames) > $k) $this->pop();
        $this->reopen($again);
    }

    private function reopen(array $frames): void
    {
        foreach ($frames as $f) {
            if (++$this->reopened > self::MAX_REOPEN) return;
            $this->frames[] = $this->frame($f['tag'], $f['value'], $f['id'], $f['late']);
        }
    }

    /** [*] — новый пункт ближайшего списка. Вне списка это обычный текст. */
    private function item(): void
    {
        $again = [];
        for ($k = count($this->frames) - 1; $k > 0; $k--) {
            $tag = $this->frames[$k]['tag'];
            if ($tag === 'list') break;
            if (isset(self::BLOCK[$tag])) { $k = 0; break; }
            if ($tag !== 'li') array_unshift($again, $this->frames[$k]);
        }
        if ($k === 0) {
            $this->text('[*]');
            return;
        }
        while (count($this->frames) - 1 > $k) $this->pop();
        $this->frames[] = $this->frame('li');
        $this->reopen($again);
        $this->skip_nl = 1;
    }

    /** Закрывает верхний тег и отдаёт его HTML родителю. */
    private function pop(): void
    {
        $f    = array_pop($this->frames);
        $html = $f['html'];
        $skip = $this->skip_nl;

        switch ($f['tag']) {
            case 'b': case 'u': case 'i': case 's':
                static $css = ['b' => 'font-weight: bold', 'u' => 'text-decoration: underline', 'i' => 'font-style: italic', 's' => 'text-decoration: line-through'];
                $html = $html === '' ? '' : '<span style="' . $css[$f['tag']] . ';" class="mycode_' . $f['tag'] . '">' . $html . '</span>';
                break;
            case 'color': case 'size': case 'font':
                static $prop = ['color' => 'color', 'size' => 'font-size', 'font' => 'font-family'];
                $html = $html === '' ? '' : '<span style="' . $prop[$f['tag']] . ': ' . $this->attr((string)$f['value']) . ';" class="mycode_' . $f['tag'] . '">' . $html . '</span>';
                break;
            case 'url':
                // Ссылка внутри ссылки невозможна: остаётся текст
                $html = $f['value'] === null || $this->in_link() || trim($html) === '' ? $html : $this->link($f['value'], $html);
                break;
            case 'email':
                $html = $this->in_link() || trim($html) === '' ? $html : $this->mail($f['value'], $html);
                break;
            case 'me': case 'slap':
                $who  = $this->attr((string)($this->options['me_username'] ?? ''), false);
                $html = '<span style="color: red;" class="mycode_' . $f['tag'] . '">* ' . $who . ' '
                      . ($f['tag'] === 'me' ? $html : 'slaps ' . $html . ' around a bit with a large trout') . '</span>';
                break;
            case 'align': case 'left': case 'center': case 'right':
                $html = '<div style="text-align: ' . ($f['tag'] === 'align' ? $f['value'] : $f['tag']) . ';" class="mycode_align">' . $this->trim_br($html, false) . '</div>';
                $skip = 1;
                break;
            case 'spoiler':
                $html = $this->spoiler($this->trim_br($html));
                $skip = 1;
                break;
            case 'quote':
                $html = $this->quote($f['value'], $this->trim_br($html));
                $skip = 2;
                break;
            case 'li':
                $html = '<li>' . $this->trim_br($html, false) . "</li>\n";
                $skip = 1;
                break;
            case 'list':
                $html = $html === '' ? '' : ($f['value'] === null
                    ? '<ul class="mycode_list">' . $html . '</ul>'
                    : '<ol type="' . $f['value'] . '" class="mycode_list">' . $html . '</ol>');
                $skip = 1;
                break;
            case 'td':
                $html = '<td>' . $this->trim_br($html) . '</td>';
                $skip = 1;
                break;
            case 'tr':
                $html = $html === '' ? '' : '<tr>' . $html . '</tr>';
                $skip = 1;
                break;
            case 'table':
                $html = $html === '' ? '' : '<table class="table table-bordered mycode_table">' . $html . '</table>';
                $skip = 1;
                break;
        }
        $this->frames[count($this->frames) - 1]['html'] .= $html;
        $this->skip_nl = $skip;
    }

    /** Теги с неразбираемым содержимым. */
    private function raw(array $t): void
    {
        switch ($t['name']) {
            case 'url':
                $this->out($this->in_link() ? $this->escape($t['body']) : $this->link($t['value'], $this->link_name($t['body'])));
                break;
            case 'email':
                $this->out($this->in_link() ? $this->escape($t['body']) : $this->mail($t['value'], $this->escape($t['body'])));
                break;
            case 'img':
                $this->out(!empty($this->options['allow_imgcode'])
                    ? $this->image($t['body'], $t['value'])
                    : '[Image: ' . ($this->in_link() ? $this->escape($t['body']) : $this->link($this->encode($t['body']), $this->link_name($t['body']))) . ']');
                break;
            case 'video':
                $html = !empty($this->options['allow_videocode']) ? $this->video($t['value'], $t['body']) : '';
                $this->out($html !== '' ? $html
                    : ($this->in_link() ? $this->escape($t['body']) : $this->link($this->encode($t['body']), $this->link_name($t['body']))));
                break;
            case 'code':
                $this->out($this->code($t['body']), 1);
                break;
            case 'php':
                $this->out($this->php($t['body']), 1);
                break;
            case 'nfo':
                $body = trim($t['body'], "\n");
                $this->out(trim($body) === '' ? '' : '<pre class="mycode_nfo" style="background:#0d0d0d;color:#33ff66;font-family:&quot;Courier New&quot;,monospace;'
                    . 'padding:1em;border-radius:6px;overflow-x:auto;white-space:pre;line-height:1.2;">' . $this->escape($body) . '</pre>', 1);
                break;
        }
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Текст: экранирование, ссылки, смайлики, подсветка
    // ═════════════════════════════════════════════════════════════════════════

    /** Сообщение без BBCode: только текст, смайлики и /me. */
    private function render_plain(string $s): string
    {
        $html = '';
        foreach (preg_split('~\x01(/?)(me|slap)\x02~i', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $k => $part) {
            if ($k % 3 === 0) {
                $html .= $this->format_text($part, true);
            } elseif ($k % 3 === 2) {
                $who   = $this->attr((string)($this->options['me_username'] ?? ''), false);
                $html .= !empty($closing) ? '</span>' : '<span style="color: red;" class="mycode_' . strtolower($part) . '">* ' . $who . ' ';
            } else {
                $closing = $part === '/';
            }
        }
        return $html;
    }

    /** Обычный текст: каждый кусочек либо распознан, либо экранирован. */
    private function format_text(string $s, bool $in_link): string
    {
        $auto = !$in_link && (!isset($this->options['allow_auto_url']) || (int)$this->options['allow_auto_url'] === 1);
        $sm   = !empty($this->options['allow_smilies']) ? $this->smilies() : ['regex' => '', 'img' => []];

        // Адреса ищутся всегда: внутри них не должно быть смайликов
        $regex = '~(?<url>(?<![\w/@.=&])(?i:(?:https?|ftp)://|magnet:\?|www\.)[^\s<>"\[\]]+(?:\[\][^\s<>"\[\]]*)*)'
               . '|(?<ent>&\#\d{1,7};)'
               . ($sm['regex'] !== '' ? '|(?<sm>' . $sm['regex'] . ')' : '')
               . (self::TYPOGRAPHY ? '|(?<ty>\((?i:c|r|tm)\))' : '')
               . '~u';

        $html = '';
        $pos  = 0;
        if (preg_match_all($regex, $s, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
            foreach ($found as $m) {
                [$raw, $at] = $m[0];
                $html .= $this->escape(substr($s, $pos, $at - $pos));
                $pos   = $at + strlen($raw);
                if (isset($m['url'][0])) {
                    [$url, $tail] = $this->cut_url($raw);
                    $safe  = $auto ? $this->safe_url($url) : null;
                    $html .= $safe === null ? $this->escape($url) : $this->link($safe, $this->link_name($url));
                    $pos  -= strlen($tail);
                    // Хвост («)», «.») разбирается дальше отдельно, чтобы не потерять смайлик после адреса
                    if ($tail !== '') {
                        $html .= $this->escape($tail);
                        $pos  += strlen($tail);
                    }
                } elseif (isset($m['ent'][0])) {
                    $html .= $raw;
                } elseif (isset($m['sm'][0])) {
                    $html .= $sm['img'][$raw];
                } else {
                    $html .= ['(c)' => '&copy;', '(r)' => '&reg;', '(tm)' => '&#8482;'][strtolower($raw)];
                }
            }
        }
        $html .= $this->escape(substr($s, $pos));

        return isset($this->options['nl2br']) && !$this->options['nl2br'] ? $html : str_replace("\n", "<br />\n", $html);
    }

    /** Экранирует текст и подсвечивает слова поиска. */
    private function escape(string $s): string
    {
        if ($s === '') return '';
        $s = preg_replace('~&(?!#\d{1,7};)~', '&amp;', $s) ?? '';
        // $ — чтобы готовое сообщение можно было без опаски подставлять в preg_replace()
        $s = str_replace(['<', '>', '$'], ['&lt;', '&gt;', '&#36;'], $s);
        foreach ($this->highlight as $regex => $replacement) {
            $s = @preg_replace($regex, $replacement, $s) ?? $s;
        }
        return $s;
    }

    private function attr(string $s, bool $double = true): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $double);
    }

    /** Убирает пустые строки по краям блока. */
    private function trim_br(string $html, bool $start = true): string
    {
        $from = 0;
        $to   = strlen($html);
        while ($to >= 7 && substr_compare($html, "<br />\n", $to - 7, 7) === 0) $to -= 7;
        while ($start && $from + 7 <= $to && substr_compare($html, "<br />\n", $from, 7) === 0) $from += 7;
        return substr($html, $from, $to - $from);
    }

    /** @return array{regex: string, img: array<string,string>} */
    private function smilies(): array
    {
        if (self::$smilies !== null) return self::$smilies;
        global $cache, $BASEURL, $pic_base_url;

        $img = [];
        foreach ((is_object($cache) ? $cache->read('smilies') : null) ?: [] as $code => $file) {
            $code = (string)$code;
            if ($code === '' || !is_string($file)) continue;
            $img[$code] = '<img style="cursor: pointer;" src="' . $this->attr($BASEURL . '/' . $pic_base_url . 'smilies/' . $file) . '" class="smilie" alt="' . $this->attr($file) . '" border="0" />';
        }
        $codes = array_map('strval', array_keys($img));
        usort($codes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));   // длинные раньше

        return self::$smilies = ['regex' => implode('|', array_map(static fn(string $c): string => preg_quote($c, '~'), $codes)), 'img' => $img];
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Ссылки
    // ═════════════════════════════════════════════════════════════════════════

    /** Адрес, готовый для href (ещё без экранирования), или null, если такой нельзя. */
    private function safe_url(string $url): ?string
    {
        // Числовые сущности раскрываются до проверки, иначе за ними можно спрятать протокол
        $url = preg_replace_callback('~&#(\d{1,7});~', static fn(array $m): string => (string)mb_chr((int)$m[1], 'UTF-8'), trim($url)) ?? '';
        $url = trim(preg_replace('~[\x00-\x1F\x7F]~', '', $url) ?? '');
        if ($url === '' || $url === '#') return null;

        if (preg_match('~^([a-z][a-z0-9+.\-]*):(?!\d{1,5}(?:[/?#]|$))~i', $url, $m)) {
            if (!in_array(strtolower($m[1]), self::URL_SCHEMES, true)) return null;
        } elseif (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        } elseif ($url[0] === '/') {
            global $BASEURL;
            $url = rtrim((string)$BASEURL, '/') . $url;
        } else {
            $url = 'http://' . $url;
        }
        return $this->encode($url);
    }

    private function encode(string $url): string
    {
        return strtr($url, self::URL_ENTITIES);
    }

    /** Отделяет от найденного в тексте адреса знаки препинания: [адрес, хвост]. */
    private function cut_url(string $url): array
    {
        $end   = strlen($url);
        $extra = substr_count($url, ')') - substr_count($url, '(');     // лишние закрывающие скобки
        while ($end > 0) {
            $c = $url[$end - 1];
            if ($c === ')' && $extra > 0) {
                $extra--;
            } elseif (!str_contains('.,;:!?\'*', $c)) {
                break;
            }
            $end--;
        }
        return [substr($url, 0, $end), substr($url, $end)];
    }

    /** Подпись ссылки, у которой нет своего текста. */
    private function link_name(string $url): string
    {
        if ((!isset($this->options['shorten_urls']) || !empty($this->options['shorten_urls'])) && mb_strlen($url) > 55) {
            $url = mb_substr($url, 0, 40) . '...' . mb_substr($url, -10);
        }
        return $this->escape($url);
    }

    private function link(string $url, string $html): string
    {
        $rel = !empty($this->options['nofollow_on']) ? 'noopener nofollow' : 'noopener';
        return '<a href="' . $this->attr($url) . '" target="_blank" rel="' . $rel . '" class="mycode_url">' . $html . '</a>';
    }

    private function mail(string $email, string $html): string
    {
        return '<a href="mailto:' . $this->attr($this->encode($email)) . '" class="mycode_email">' . $html . '</a>';
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Блоки
    // ═════════════════════════════════════════════════════════════════════════

    private function lang(string $key, string $fallback): string
    {
        global $lang;
        return $this->attr((string)($lang->global[$key] ?? $fallback), false);
    }

    private function quote(?array $q, string $html): string
    {
        global $BASEURL;
        if ($html === '') return '';

        $box = '<blockquote class="mycode_quote ags-quote bg-body-tertiary rounded-3 px-3 py-2 mx-0 mb-3" style="border: 0; border-left: 3px solid var(--bs-primary); box-shadow: none;">';
        if ($q === null || ($q['name'] === '' && !$q['pid'])) {
            return $box . '<cite class="d-block small text-body-secondary fst-normal mb-1"><i class="fa-solid fa-quote-left text-primary me-2"></i>'
                 . $this->lang('quote_plain', 'Quote') . '</cite>' . $html . '</blockquote>';
        }

        $date = $q['time'] > 0 && $q['time'] < TIMENOW ? '<span class="ms-1">(' . my_datee('relative', $q['time']) . ')</span>' : '';
        $back = '';
        $archive = defined('IN_ARCHIVE');
        $link_to = $archive ? 'get_comment_link' : 'get_post_link';
        // Вне форума функции ссылок может не быть (например, в предпросмотре раздачи)
        if ($q['pid'] > 0 && !$this->in_link() && function_exists($link_to)) {
            $url     = rtrim((string)$BASEURL, '/') . '/' . $link_to($q['pid']) . '#pid' . $q['pid'];
            $title   = $archive ? $this->lang('quote_go_comment', 'Go to comment') : $this->lang('quote_go_post', 'Go to post');
            $back    = '<span class="ms-auto"><a href="' . $url . '" class="link-secondary text-decoration-none" title="' . $title . '"><i class="fa-solid fa-arrow-up-right-from-square"></i></a></span>';
        }
        $wrote = mb_strtolower(rtrim($this->lang('quote', 'Wrote:'), ': '));

        return $box . '<div class="d-flex align-items-center gap-2 small text-body-secondary mb-1"><i class="fa-solid fa-quote-left text-primary"></i>'
             . '<span><strong class="text-body">' . $this->escape($q['name']) . '</strong> ' . $wrote . $date . '</span>' . $back . '</div>'
             . '<div class="lh-base text-body">' . $html . '</div></blockquote>';
    }

    private function spoiler(string $html): string
    {
        if ($this->in_link()) return $html;     // кнопка-ссылка внутри ссылки не работает
        // Номер не повторяется и между сообщениями, подгруженными через AJAX
        self::$page_id ??= bin2hex(random_bytes(3));
        $id = 'mycode-spoiler-' . self::$page_id . '-' . (++self::$spoilers);

        return '<div class="mycode_spoiler my-2"><a class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" href="#' . $id . '" role="button" aria-expanded="false" aria-controls="' . $id . '">'
             . '<i class="fa-solid fa-eye"></i> ' . $this->lang('spoiler_show', 'Spoiler (click to show)') . '</a>'
             . '<div class="collapse mt-2 p-2 border rounded bg-body-tertiary" id="' . $id . '">' . $html . '</div></div>';
    }

    private function code_box(string $title, string $html, string $class = ''): string
    {
        // Printing and feeds have no scripts, a button there would be just a word
        $copy = in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['printthread.php', 'syndication.php', 'rss.php'], true)
            ? ''
            : '<button type="button" class="code-copy btn btn-sm btn-outline-secondary rounded-pill py-0 px-2 ms-2" data-copied="' . $this->lang('code_copied', 'Copied') . '">'
                . $this->lang('code_copy', 'Copy') . '</button>';
        return '<div class="codeblock' . $class . '"><div class="title">' . $title . $copy . '</div><div class="body" dir="ltr"><code>' . $html . '</code></div></div>';
    }

    /** Отступы и переводы строк в коде. */
    private function code_space(string $html): string
    {
        return str_replace(["\t", '  ', "\n "], ['&nbsp;&nbsp;&nbsp;&nbsp;', '&nbsp;&nbsp;', "\n&nbsp;"], $html);
    }

    private function code(string $code): string
    {
        $code = rtrim(preg_replace('~^(?:[ \t]*\n)+~', '', $code) ?? $code);
        if ($code === '') return '';
        $highlight = $this->highlight;
        $this->highlight = [];
        $html = str_replace(["\n", '\\'], ["<br />\n", '&#92;'], $this->code_space($this->escape($code)));
        $this->highlight = $highlight;
        return $this->code_box($this->lang('code_title', 'Code:'), $html);
    }

    private function php(string $code): string
    {
        $code = rtrim(preg_replace('~^(?:[ \t]*\n)+~', '', $code) ?? $code);
        if ($code === '') return '';

        $added = !preg_match('~^\s*<\?~', $code);
        $html  = (string)@highlight_string($added ? "<?php\n" . $code : $code, true);
        // До PHP 8.3 внутри <br /> и &nbsp;, начиная с 8.3 — обычные переводы строк и пробелы
        $html  = preg_replace('~^.*?<code[^>]*>\n?|\n?</code>.*$~s', '', $html) ?? '';
        $html  = str_replace(['<br />', '&nbsp;'], ["\n", ' '], $html);
        if ($added) {
            $html = preg_replace('~&lt;\?php\s~', '', $html, 1) ?? $html;
        }
        $html = preg_replace('~<span style="color: #[0-9A-F]{6}"></span>~i', '', $html) ?? $html;
        // Пробелы меняются только в тексте, не в самих тегах подсветки
        $html = preg_replace_callback('~(<[^>]*>)|[^<]+~', fn(array $m): string => isset($m[1]) && $m[1] !== '' ? $m[1] : $this->code_space($m[0]), trim($html, "\n")) ?? $html;
        $html = str_replace(["\n", '\\', '$'], ["<br />\n", '&#92;', '&#36;'], $html);

        return $this->code_box($this->lang('php_code_title', 'PHP Code:'), $html, ' phpcodeblock');
    }

    private function image(string $url, array $v): string
    {
        $name = rawurldecode(basename((string)(parse_url($url, PHP_URL_PATH) ?: $url)));
        $name = mb_scrub($name, 'UTF-8');
        if (mb_strlen($name) > 40) $name = mb_substr($name, 0, 28) . '…' . mb_substr($name, -8);
        $name = $this->attr($name);
        $url  = $this->attr($this->encode($url));

        if ($v['align'] !== '') $this->floated = true;
        if ($v['w'] && $v['h']) {
            $w = min(2000, $v['w']);
            $h = min(2000, $v['h']);
            $size = ' width="' . $w . '" height="' . $h . '"';
            $box  = "width:{$w}px;height:{$h}px;";
        } else {
            $size = ' style="max-width:400px;"';
            $box  = 'width:300px;height:180px;';
        }
        // Внутри ссылки второй ссылки быть не может
        $original = $this->in_link() ? ''
            : '<a href="' . $url . '" target="_blank" rel="noopener nofollow" class="small mt-1">' . $this->lang('img_open_original', 'Open original') . '</a>';

        return '<span class="mycode_img d-inline-block align-top"' . ($v['align'] !== '' ? ' style="float: ' . $v['align'] . ';"' : '') . '>'
             . '<img src="' . $url . '" loading="lazy"' . $size . ' alt="[Image: ' . $name . ']" class="rounded" onerror="this.nextElementSibling.classList.replace(\'d-none\',\'d-flex\');this.remove();" />'
             . '<span class="mycode_img_fallback d-none flex-column align-items-center justify-content-center text-center rounded border bg-body-tertiary text-body-secondary p-3" style="' . $box . 'max-width:100%;">'
             . '<i class="fa-regular fa-image fa-2x mb-2 opacity-50"></i>'
             . '<span class="fw-semibold small">' . $this->lang('img_unavailable', 'Image unavailable') . '</span>'
             . '<span class="small text-truncate w-100 opacity-75" title="' . $name . '">' . $name . '</span>' . $original . '</span></span>';
    }

    /** Файл mp4/webm/ogg или плеер YouTube, Vimeo, Dailymotion. '' — показать ссылку. */
    private function video(string $type, string $url): string
    {
        $p    = parse_url(html_entity_decode($url)) ?: [];
        $path = (string)($p['path'] ?? '');
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['mp4', 'webm', 'ogg'], true)) {
            return '<video controls="controls" preload="metadata" class="mycode_video rounded" style="max-width:300px; width:100%; height:auto;">'
                 . '<source src="' . $this->attr($this->encode($url)) . '" type="video/' . $ext . '" />Your browser does not support the video tag.</video>';
        }

        $host = preg_replace('~^(?:www|m|music)\.~', '', strtolower((string)($p['host'] ?? '')));
        parse_str((string)($p['query'] ?? ''), $q);
        $src = '';
        if (in_array($host, ['youtube.com', 'youtube-nocookie.com', 'youtu.be'], true)) {
            $id = $host === 'youtu.be' ? ltrim($path, '/') : (is_string($q['v'] ?? null) ? $q['v'] : (preg_match('~^/(?:embed|shorts|live|v)/([^/]+)~', $path, $m) ? $m[1] : ''));
            if (preg_match('~^[\w-]{6,20}$~', $id)) $src = 'https://www.youtube-nocookie.com/embed/' . $id;
        } elseif (in_array($host, ['vimeo.com', 'player.vimeo.com'], true)) {
            if (preg_match('~/(\d{5,12})(?:/|$)~', $path, $m)) $src = 'https://player.vimeo.com/video/' . $m[1];
        } elseif (in_array($host, ['dailymotion.com', 'dai.ly'], true)) {
            if (preg_match('~^/(?:embed/)?(?:video/)?([a-z0-9]{5,12})(?:_|/|$)~i', $path, $m)) $src = 'https://www.dailymotion.com/embed/video/' . $m[1];
        }

        return $src === '' ? '' : '<iframe width="660" height="515" style="max-width:100%;" src="' . $src . '" frameborder="0" loading="lazy" allowfullscreen="true"></iframe>';
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Карточки раздач [torrent=ID]
    // ═════════════════════════════════════════════════════════════════════════

    private function torrent_ids(): array
    {
        $ids = [];
        foreach ($this->tokens as $t) {
            if ($t['type'] === 'void' && $t['name'] === 'torrent') $ids[] = $t['value'];
        }
        return $ids;
    }

    /** Один запрос на все ещё не загруженные ID. */
    private function load_torrents(array $ids): void
    {
        global $db;
        $ids = array_values(array_diff(array_unique(array_map('intval', $ids)), array_keys($this->torrent_cache)));
        if (!$ids) return;

        $q = $db->sql_query_prepared(
            'SELECT t.id, t.name, t.size, t.seeders, t.leechers, t.t_image, c.name AS catname
             FROM torrents t LEFT JOIN categories c ON c.id = t.category
             WHERE t.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        foreach ($ids as $id) $this->torrent_cache[$id] = null;     // чтобы не спрашивать удалённые снова
        while ($q && ($row = $db->fetch_array($q))) {
            $this->torrent_cache[(int)$row['id']] = $row;
        }
    }

    private function torrent_card(int $tid): string
    {
        $t = $this->torrent_cache[$tid] ?? null;
        if (!$t) {
            return '<span class="mycode_torrent_card mycode_torrent_missing card d-inline-flex flex-row align-items-center gap-3 my-2 px-3 py-3 bg-body-tertiary text-body-secondary" style="max-width:440px;width:100%;border-style:dashed;border-radius:.6rem;">'
                 . '<i class="fa-solid fa-ban fa-2x opacity-50"></i><span class="d-flex flex-column"><span class="fw-semibold">Torrent unavailable</span>'
                 . '<span class="small opacity-75">Torrent #' . $tid . ' was deleted or does not exist</span></span></span>';
        }

        // Заглушка лежит снизу, постер её закрывает. Файла нет — onerror убирает картинку.
        $poster = trim((string)($t['t_image'] ?? ''));
        $img    = $poster === '' ? '' : '<img src="' . $this->attr($poster) . '" class="position-absolute top-0 start-0 w-100 h-100" style="object-fit:cover;max-width:none;max-height:none;margin:0;border-radius:0;" loading="lazy" alt="" onerror="this.remove()" />';

        return '<a href="' . $this->attr(get_torrent_link((int)$t['id'])) . '" class="mycode_torrent_card card d-flex flex-row align-items-stretch overflow-hidden text-decoration-none text-body my-2" style="max-width:440px;width:100%;border-radius:.6rem;">'
             . '<span class="mycode_torrent_poster d-block position-relative overflow-hidden flex-shrink-0" style="width:64px;min-height:90px;background:linear-gradient(135deg,#2b3240 0%,#151a23 100%);">'
             . '<span class="mycode_torrent_noposter position-absolute top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center text-white-50"><i class="fa-solid fa-film fa-xl opacity-75"></i></span>' . $img . '</span>'
             . '<span class="card-body d-flex flex-column justify-content-center py-2 px-3" style="min-width:0;gap:.15rem;">'
             . '<span class="fw-bold text-truncate"><i class="fa-solid fa-magnet me-1"></i>' . $this->attr((string)$t['name']) . '</span>'
             . '<span class="text-muted small">' . $this->attr((string)($t['catname'] ?? '')) . ' &#183; ' . mksize((float)$t['size'])
             . ' &#183; <span class="text-success">' . (int)$t['seeders'] . ' seeders</span> &#183; <span class="text-danger">' . (int)$t['leechers'] . ' leechers</span></span></span></a>';
    }
}
