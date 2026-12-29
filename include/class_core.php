<?php


declare(strict_types=1);

class ArtCore
{
    public array  $input        = [];
    public array  $cookies      = [];
    public array  $user         = [];
    public array  $usergroup    = [];
    public array  $settings     = [];
    public bool   $seo_support  = false;
    public array  $config       = [];
    public string $request_method = "";
    public mixed $session = null;
    public string $post_code    = '';
    public mixed  $cache        = null;

    public array $ignore_clean_variables = [];

    public array $clean_variables = [
        "int" => [
            "tid", "pid", "uid",
            "eid", "pmid", "fid",
            "aid", "rid", "sid",
            "vid", "cid", "bid",
            "hid", "gid", "mid",
            "wid", "lid", "iid",
            "did", "qid", "id"
        ],
        "pos" => [
            "page", "perpage"
        ],
        "a-z" => [
            "sortby", "order"
        ]
    ];

    public array $binary_fields = [
        'adminlog'      => ['ipaddress' => true],
        'adminsessions' => ['ip' => true],
        'maillogs'      => ['ipaddress' => true],
        'moderatorlog'  => ['ipaddress' => true],
        'sitelog'       => ['ipaddress' => true],
        'pollvotes'     => ['ipaddress' => true],
        'posts'         => ['ipaddress' => true],
        'privatemessages' => ['ipaddress' => true],
        'searchlog'     => ['ipaddress' => true],
        'sessions'      => ['ip' => true],
        'threadratings' => ['ipaddress' => true],
        'users'         => ['regip' => true, 'lastip' => true],
        'spamlog'       => ['ipaddress' => true],
    ];

    const INPUT_STRING = 0;
    const INPUT_INT    = 1;
    const INPUT_ARRAY  = 2;
    const INPUT_FLOAT  = 3;
    const INPUT_BOOL   = 4;

    // ----------------------------
    // КОНСТРУКТОР
    // ----------------------------
    function __construct()
    {
        $protected = ["_GET", "_POST", "_SERVER", "_COOKIE", "_FILES", "_ENV", "GLOBALS"];
        foreach ($protected as $var) {
            if (isset($_POST[$var]) || isset($_GET[$var]) || isset($_COOKIE[$var]) || isset($_FILES[$var])) {
                http_response_code(400);
                die("Hacking attempt");
            }
        }

        if (defined("IGNORE_CLEAN_VARS")) {
            $this->ignore_clean_variables = is_array(IGNORE_CLEAN_VARS)
                ? IGNORE_CLEAN_VARS
                : [IGNORE_CLEAN_VARS];
        }

        $this->parse_incoming($_GET);
        $this->parse_incoming($_POST);

        $this->request_method = match($_SERVER['REQUEST_METHOD'] ?? '') {
            'POST' => 'post',
            'GET'  => 'get',
            default => ''
        };

        $this->clean_input();
    }

    // ----------------------------
    // ВХОДНЫЕ ДАННЫЕ
    // ----------------------------
    function parse_incoming(array $array): void
    {
        foreach ($array as $key => $val) {
            $this->input[$key] = $val;
        }
    }

    function parse_cookies(): void
    {
        global $cookieprefix;

        // Та же чистка, что в my_setcookie(); точку в имени cookie сам PHP меняет на "_"
        $prefix = str_replace(["\n", "\r", " "], "", (string)($cookieprefix ?? ""));
        $prefix = str_replace(".", "_", $prefix);

        $this->cookies = $_COOKIE;

        if ($prefix === "") {
            return;
        }

        // Cookie с нашим префиксом важнее одноимённой без него
        foreach ($_COOKIE as $key => $val) {
            $key = (string)$key;
            if (str_starts_with($key, $prefix) && $key !== $prefix) {
                $this->cookies[substr($key, strlen($prefix))] = $val;
            }
        }
    }

    function clean_input(): void
    {
        foreach ($this->clean_variables as $type => $variables) {
            foreach ($variables as $var) {
                if (in_array($var, $this->ignore_clean_variables, true)) {
                    continue;
                }

                if (!isset($this->input[$var])) {
                    continue;
                }

                $this->input[$var] = match($type) {
                    'int' => $this->get_input($var, self::INPUT_INT),
                    'a-z' => preg_replace("#[^a-z\.\-_]#i", "", $this->get_input($var)),
                    'pos' => (
                        ($this->input[$var] < 0 && $var !== "page") ||
                        ($var === "page" && $this->input[$var] !== "last" && $this->input[$var] < 0)
                    ) ? 0 : $this->input[$var],
                    default => $this->input[$var]
                };
            }
        }
    }

    function get_input(string $name, int $type = self::INPUT_STRING): int|float|array|string|bool
    {
        return match($type) {
            self::INPUT_ARRAY => (isset($this->input[$name]) && is_array($this->input[$name]))
                ? $this->input[$name]
                : [],

            self::INPUT_INT => (isset($this->input[$name]) && is_numeric($this->input[$name]))
                ? (int)$this->input[$name]
                : 0,

            self::INPUT_FLOAT => (isset($this->input[$name]) && is_numeric($this->input[$name]))
                ? (float)$this->input[$name]
                : 0.0,

            self::INPUT_BOOL => (isset($this->input[$name]) && is_scalar($this->input[$name]))
                ? (bool)$this->input[$name]
                : false,

            default => (isset($this->input[$name]) && is_scalar($this->input[$name]))
                ? $this->input[$name]
                : ''
        };
    }


    // ----------------------------
    // ОШИБКИ
    // ----------------------------
    function trigger_generic_error(string $code): void
    {
        $message = match($code) {
            'cache_no_write'       => 'The data cache directory (cache/) needs to exist and be writable by the web server.',
            'apcu_load_error'      => 'APCu needs to be configured with PHP to use the APCu cache support.',
            'memcache_load_error'  => 'Your server does not have memcache support enabled.',
            'memcached_load_error' => 'Your server does not have memcached support enabled.',
            'redis_load_error'     => 'Your server does not have redis support enabled.',
            default                => 'An internal configuration error occurred.',
        };

        stderr($message, 'Configuration Error', 500, 'general');
    }

   
}

// ----------------------------
// ГЛОБАЛЬНЫЕ ПЕРЕМЕННЫЕ ГРУПП
// ----------------------------
$grouppermignore = ["gid", "type", "title", "description", "namestyle"];

$groupzerogreater = [
    'attachquota',
    'pmquota',
    'maxpmrecipients',
];

$groupzerolesser = [
];

$groupxgreater = [
];

$grouppermbyswitch = [
    'attachquota'     => 'canpostattachments',
    'pmquota'         => 'canusepms',
    'maxpmrecipients' => 'canusepms',
];

$displaygroupfields = ["title", "description", "namestyle"];
