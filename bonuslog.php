<?php
declare(strict_types=1);

/**
 * My bonus history: every change of my seedbonus (table bonus_logs).
 */

define('THIS_SCRIPT', 'bonuslog.php');
define('SCRIPTNAME', 'bonuslog.php');

require_once 'global.php';
$lang->load('bonuslog');
$L = $lang->bonuslog;
require_once INC_PATH . '/functions_bonuslog.php';

if (empty($artcore->user['id'])) {
    header('Location: ' . $BASEURL . '/member.php?action=login');
    exit;
}

$uid     = (int)$artcore->user['id'];
$e       = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
$type    = $_GET['type'] ?? '';
$type    = is_string($type) && isset(BONUS_LOG_TYPES[$type]) ? $type : '';
$perPage = 50;

$month   = bonus_log_totals($uid, null, TIMENOW - 30 * 86400);
$filter  = bonus_log_totals($uid, $type ?: null);
$pages   = max(1, (int)ceil($filter['count'] / $perPage));
$page    = min($pages, max(1, (int)($_GET['page'] ?? 1)));   // дальше последней страницы не уходим
$rows    = bonus_log_fetch($uid, $type ?: null, $perPage, ($page - 1) * $perPage);

$url = static fn(array $p): string => $BASEURL . '/bonuslog.php' . ($p ? '?' . http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== 1)) : '');

stdhead($L['page_title']);
?>
<link rel="stylesheet" href="<?= $BASEURL ?>/include/templates/default/style/st-ui.css?ver=61">

<div class="container-md st-page">

  <!-- Header -->
  <div class="st-card st-head mb-3">
    <div class="st-head__icon st-soft-primary"><i class="fa-solid fa-clock-rotate-left"></i></div>
    <div class="min-w-0 flex-grow-1">
      <h1 class="st-title"><?= $e($L['head_title']) ?></h1>
      <div class="st-meta"><?= $e($L['head_desc']) ?></div>
    </div>
    <a class="btn btn-sm btn-outline-primary st-pill" href="<?= $BASEURL ?>/mybonus.php">
      <i class="fa-solid fa-coins me-1"></i><?= $e($L['btn_my_bonuses']) ?>
    </a>
  </div>

  <!-- KPI -->
  <div class="row g-3 mb-3">
    <div class="col-12 col-md-4">
      <div class="st-kpi">
        <span class="st-ico st-soft-primary"><i class="fa-solid fa-wallet"></i></span>
        <div class="min-w-0">
          <div class="st-kpi__val"><?= $e(number_format((float)$artcore->user['seedbonus'], 1)) ?></div>
          <div class="st-kpi__lbl"><?= $e($L['lbl_balance_now']) ?></div>
        </div>
      </div>
    </div>
    <div class="col-12 col-md-4">
      <div class="st-kpi">
        <span class="st-ico st-soft-success"><i class="fa-solid fa-arrow-trend-up"></i></span>
        <div class="min-w-0">
          <div class="st-kpi__val"><?= $month['plus'] > 0 ? $e(bonus_log_amount($month['plus'])) : '0' ?></div>
          <div class="st-kpi__lbl"><?= $e($L['lbl_received_30']) ?></div>
        </div>
      </div>
    </div>
    <div class="col-12 col-md-4">
      <div class="st-kpi">
        <span class="st-ico st-soft-danger"><i class="fa-solid fa-arrow-trend-down"></i></span>
        <div class="min-w-0">
          <div class="st-kpi__val"><?= $month['minus'] > 0 ? $e(bonus_log_amount(-$month['minus'])) : '0' ?></div>
          <div class="st-kpi__lbl"><?= $e($L['lbl_spent_30']) ?></div>
        </div>
      </div>
    </div>
  </div>

  <!-- Tabs -->
  <nav class="d-flex flex-wrap gap-2 mb-3">
    <a class="btn btn-sm st-pill <?= $type === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= $e($url([])) ?>">
      <?= $e($L['tab_all']) ?>
    </a>
    <?php foreach (BONUS_LOG_TYPES as $k => [, $icon]): if ($k === 'other') continue; ?>
      <a class="btn btn-sm st-pill <?= $type === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= $e($url(['type' => $k])) ?>">
        <i class="fa-solid <?= $icon ?> me-1"></i><?= $e($L['type_' . $k]) ?>
      </a>
    <?php endforeach; ?>
  </nav>

  <!-- Table -->
  <div class="st-card mb-3 overflow-hidden">
    <?php if (!$rows): ?>
      <div class="st-empty">
        <div class="st-ico st-soft-muted"><i class="fa-solid fa-receipt"></i></div>
        <div><?= $e($L['empty_nothing']) ?></div>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th><?= $e($L['th_date']) ?></th>
              <th><?= $e($L['th_what_for']) ?></th>
              <th class="text-end"><?= $e($L['th_change']) ?></th>
              <th class="text-end"><?= $e($L['th_balance']) ?></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r):
              $a = (float)$r['amount'];
              $rowType = bonus_log_type((string)$r['type']);
              $icon    = BONUS_LOG_TYPES[$rowType][1];
          ?>
            <tr>
              <td class="text-nowrap">
                <?= my_datee('d.m.Y', (int)$r['added']) ?>
                <div class="st-meta"><?= my_datee('H:i', (int)$r['added']) ?></div>
              </td>
              <td>
                <span class="st-badge st-soft-muted">
                  <i class="fa-solid <?= $icon ?>"></i><?= $e($L['type_' . $rowType]) ?>
                </span>
                <div class="mt-1">
                  <?= $e(bonus_log_reason_text((string)$r['reason'], $L)) ?>
                  <?= $r['type'] === 'seeding' ? ' <span class="st-meta">' . $e($L['lbl_whole_day']) . '</span>' : '' ?>
                </div>
              </td>
              <td class="text-end">
                <strong class="<?= $a >= 0 ? 'text-success' : 'text-danger' ?>">
                  <?= $e(bonus_log_amount($a)) ?>
                </strong>
              </td>
              <td class="text-end st-meta">
                <?= $r['balance'] !== null ? $e(rtrim(rtrim(number_format((float)$r['balance'], 2), '0'), '.')) : '-' ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <!-- Pagination -->
  <?php if ($pages > 1): ?>
    <nav class="d-flex justify-content-center flex-wrap gap-1">
      <?php for ($i = max(1, $page - 5); $i <= min($pages, $page + 5); $i++): ?>
        <a class="btn btn-sm st-pill <?= $i === $page ? 'btn-primary' : 'btn-outline-secondary' ?>"
           href="<?= $e($url(['type' => $type, 'page' => $i])) ?>"><?= $i ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>

</div>
<?php
stdfoot();