<?php
declare(strict_types=1);
require dirname(__DIR__) . '/../foodapp/bootstrap.php';

header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive');

/* If admin_password_hash is not in config.php */
$ADM_HASH = (string)($CFG['admin_password_hash'] ?? '');
if (strncmp($ADM_HASH, '$2', 2) !== 0 || strlen($ADM_HASH) < 50) {
    http_response_code(404);
    exit('Not found');
}

$FOODAPP = dirname(__DIR__) . '/../foodapp';

/* ======(helpers)====== */
function adm_ok(): bool {
    $t = (int)($_SESSION['adm'] ?? 0);
    if (!$t) return false;
    if (time() - (int)($_SESSION['adm_last'] ?? 0) > 28800) {
        unset($_SESSION['adm'], $_SESSION['adm_last']);
        return false;
    }
    $_SESSION['adm_last'] = time();
    return true;
}
function jout($d, int $code = 200): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function tz_fmt(?string $v): string {
    if ($v === null || $v === '') return '';
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) {
        return date('Y-m-d H:i:s', strtotime($v . ' UTC'));
    }
    return $v;
}
function log_tail(int $n = 15): array {
    global $FOODAPP;
    $f = $FOODAPP . '/logs/app.log';
    if (!is_readable($f)) return [];
    $fh = fopen($f, 'rb');
    if (!$fh) return [];
    fseek($fh, max(0, (int)filesize($f) - 16384));
    $txt = (string)stream_get_contents($fh);
    fclose($fh);
    $lines = preg_split('/\r?\n/', trim($txt));
    return array_slice($lines ?: [], -$n);
}
function probe_text(string $target, ?string $enq): string {
    if ($enq === $target) return 'منو پیدا شده و صف رزرو ساخته شده؛ cron فقط صف رو پردازش می‌کنه.';
    $dow = (int)date('N');
    if ($dow === 3) return 'چهارشنبه: cron هر دقیقه دنبال منوی هفته بعد می‌گرده.';
    if ($dow === 2) return 'سه‌شنبه: cron هر ۱۵ دقیقه دنبال منوی هفته بعد می‌گرده.';
    return 'منتظر سه‌شنبه؛ تا اون موقع cron دنبال منو نمی‌گرده (فقط اجرای دستی ممکنه).';
}

function overview(): array {
    $today  = date('Y-m-d');
    $target = next_saturday_ymd();
    $enq    = job_state_get('enqueued_week');
    $week   = ($enq !== null && $enq >= $today) ? $enq : $target;

    $q = db()->prepare("SELECT updated_at FROM job_state WHERE k = ?");
    $q->execute(['cron_heartbeat']);
    $hb = $q->fetchColumn();
    $q->closeCursor();
    $hbAge = $hb ? max(0, time() - (int)strtotime($hb . ' UTC')) : null;
    $q->execute(['enqueued_week']);
    $enqAt = $q->fetchColumn();
    $q->closeCursor();

    $counts = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0, 'skipped' => 0];
    $q = db()->prepare('SELECT status, COUNT(*) c FROM reserve_jobs WHERE week_start = ? GROUP BY status');
    $q->execute([$week]);
    foreach ($q->fetchAll() as $r) $counts[$r['status']] = (int)$r['c'];

    $q = db()->prepare(
        'SELECT j.user_id, u.student_number, j.status, j.attempts, j.result, j.updated_at
         FROM reserve_jobs j LEFT JOIN users u ON u.id = j.user_id
         WHERE j.week_start = ? ORDER BY j.id LIMIT 1500'
    );
    $q->execute([$week]);
    $jobs = [];
    foreach ($q->fetchAll() as $r) {
        $jobs[] = [
            'uid' => (int)$r['user_id'], 'sn' => (string)$r['student_number'], 'status' => $r['status'],
            'attempts' => (int)$r['attempts'], 'result' => (string)$r['result'], 'at' => tz_fmt($r['updated_at']),
        ];
    }

    $users = [];
    $active = 0;
    foreach (db()->query('SELECT id, student_number, first_name, last_name, sub_start, last_run_at FROM users ORDER BY id DESC LIMIT 3000') as $r) {
        $a = sub_active($r);
        if ($a) $active++;
        $users[] = [
            'id' => (int)$r['id'], 'sn' => (string)$r['student_number'], 'active' => $a,
            'days' => sub_days_left($r), 'last' => tz_fmt($r['last_run_at']),
            'name' => trim($r['first_name'] . ' ' . $r['last_name']),
        ];
    }

    return [
        'now' => date('H:i:s'), 'week' => $week, 'enqueued' => $enq, 'enq_at' => tz_fmt($enqAt ?: null),
        'probe' => probe_text($target, $enq), 'hb_age' => $hbAge, 'counts' => $counts, 'jobs' => $jobs,
        'users' => $users, 'users_active' => $active, 'log' => log_tail(15),
    ];
}

function user_detail(int $id): ?array {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) return null;

    $info = [];
    foreach ($row as $k => $v) {
        if ($k === 'password_hash' || $k === 'last_run_result') continue;
        if (substr($k, -4) === '_enc') continue;
        $info[$k] = tz_fmt($v === null ? null : (string)$v);
    }

    $sub = null;
    if (!empty($row['sub_start'])) {
        $sub = ['active' => sub_active($row), 'days' => sub_days_left($row), 'expires' => date('Y-m-d H:i', sub_expires_at($row))];
    }

    $q = db()->prepare('SELECT f.name FROM user_priorities p JOIN foods f ON f.id = p.food_id WHERE p.user_id = ? ORDER BY p.priority');
    $q->execute([$id]);
    $prio = array_column($q->fetchAll(), 'name');

    $last = null;
    if (!empty($row['last_run_result'])) {
        $j = json_decode((string)$row['last_run_result'], true);
        if (is_array($j)) $last = ['status' => (string)($j['status'] ?? ''), 'lines' => array_map('strval', (array)($j['lines'] ?? []))];
    }

    $q = db()->prepare('SELECT week_start, status, attempts, result, updated_at FROM reserve_jobs WHERE user_id = ? ORDER BY id DESC LIMIT 6');
    $q->execute([$id]);
    $hist = [];
    foreach ($q->fetchAll() as $r) {
        $hist[] = ['week' => $r['week_start'], 'status' => $r['status'], 'attempts' => (int)$r['attempts'],
                   'result' => (string)$r['result'], 'at' => tz_fmt($r['updated_at'])];
    }

    return ['id' => $id, 'info' => $info, 'sub' => $sub, 'prio' => $prio, 'last' => $last, 'hist' => $hist];
}

/* ======(JSON API)====== */
$act = (string)($_POST['a'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act !== '') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) jout(['error' => 'csrf'], 400);
    if (!adm_ok()) jout(['error' => 'auth'], 401);
    try {
        if ($act === 'overview') jout(overview());

        if ($act === 'user') {
            $d = user_detail((int)($_POST['id'] ?? 0));
            if (!$d) jout(['error' => 'notfound'], 404);
            jout($d);
        }
    } catch (Throwable $e) {
        app_log('admin api error: ' . $e->getMessage());
        jout(['error' => 'server'], 500);
    }
    jout(['error' => 'bad'], 400);
}

/* ======(Login/Logout)====== */
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_logout'])) {
    csrf_check();
    unset($_SESSION['adm'], $_SESSION['adm_last']);
    redirect('admin.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_login'])) {
    csrf_check();
    $ip = client_ip();
    $k  = 'admin-ip:' . $ip;
    if (rate_blocked($k, 5, 900)) {
        $error = 'تلاش‌های ناموفق زیاد بوده. ۱۵ دقیقه بعد دوباره امتحان کن.';
    } else {
        $pw = (string)($_POST['password'] ?? '');
        if (strlen($pw) <= 1024 && password_verify($pw, $ADM_HASH)) {
            session_regenerate_id(true);
            $_SESSION['adm']      = time();
            $_SESSION['adm_last'] = time();
            app_log('admin login ok ip=' . $ip);
            redirect('admin.php');
        }
        rate_hit($k);
        usleep(500000);
        app_log('admin login FAIL ip=' . $ip);
        $error = 'رمز اشتباه است.';
    }
}

$logged = adm_ok();
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>پنل مدیریت | سورن سماد</title>
<link rel="preconnect" href="https://cdn.jsdelivr.net">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="stylesheet" href="assets/css/app.css">
<link rel="stylesheet" href="assets/css/admin.css">
</head>
<body>
<?php if (!$logged): ?>

<div class="adm-login">
  <div class="glass-card card-accent-top">
    <div class="adm-login-logo">
      <img src="assets/img/logo.png" alt="logo">
      <div class="card-title"><div><h2>پنل مدیریت</h2><p>ورود مدیران سیستم</p></div></div>
    </div>
    <?php if ($error): ?><div class="adm-error"><i class="fa-solid fa-triangle-exclamation"></i> <?= esc($error) ?></div><?php endif; ?>
    <form method="post" data-loading autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="do_login" value="1">
      <div class="form-group">
        <label class="form-label">رمز عبور مدیر</label>
        <div class="input-wrap">
          <i class="fa-solid fa-lock field-icon"></i>
          <input class="form-control" type="password" name="password" autocomplete="current-password" required autofocus>
          <button type="button" class="toggle-pass"><i class="fa-solid fa-eye"></i></button>
        </div>
      </div>
      <button type="submit" class="btn-gradient"><i class="fa-solid fa-arrow-right-to-bracket"></i> ورود به پنل</button>
    </form>
  </div>
</div>
<div id="toast-container"></div>
<script src="assets/js/app.js"></script>

<?php else: ?>

<header class="top-header"><div class="nav-wrapper">
  <a href="admin.php" class="brand-logo">
    <img src="assets/img/logo.png" alt="logo" class="brand-logo-img">
    <div class="brand-text">سورن | <span>مدیریت</span></div>
  </a>
  <div class="nav-actions">
    <div class="user-pill"><i class="fa-solid fa-shield-halved"></i> ادمین سیستم</div>
    <form method="post" style="margin:0">
      <?= csrf_field() ?>
      <input type="hidden" name="do_logout" value="1">
      <button type="submit" class="btn-logout"><i class="fa-solid fa-right-from-bracket"></i> <span class="hide-sm">خروج</span></button>
    </form>
  </div>
</div></header>

<main class="page-shell">
  <div class="stats-grid" id="stats"></div>
  <div class="adm-tabs">
    <button type="button" class="adm-tab active" data-tab="cron"><i class="fa-solid fa-gears"></i> مدیریت صف رزروها</button>
    <button type="button" class="adm-tab" data-tab="users"><i class="fa-solid fa-users"></i> لیست کاربران</button>
  </div>

  <div class="adm-grid">
    <!-- CronJobs Panel -->
    <section class="glass-card adm-panel active card-accent-top" id="panel-cron">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon"><i class="fa-solid fa-gears"></i></div>
          <div><h3>کرون‌جاب و رزروهای هفته بعد</h3><p id="week-line">در حال بارگذاری اطلاعات...</p></div>
        </div>
        <button type="button" class="btn-icon-sm" id="btn-refresh" title="به‌روزرسانی اطلاعات"><i class="fa-solid fa-rotate"></i></button>
      </div>

      <p class="adm-note" id="probe-line"></p>
      
      <details class="adm-log-box">
        <summary><i class="fa-solid fa-terminal"></i> مشاهده آخرین لاگ‌های سیستم</summary>
        <pre class="adm-log" id="log"></pre>
      </details>

      <div class="filter-pills" id="job-filter-pills">
        <button type="button" class="filter-pill active" data-filter="">همه وضعیت‌ها</button>
        <button type="button" class="filter-pill" data-filter="pending">در صف</button>
        <button type="button" class="filter-pill" data-filter="running">در حال اجرا</button>
        <button type="button" class="filter-pill" data-filter="done">انجام شد</button>
        <button type="button" class="filter-pill" data-filter="failed">ناموفق</button>
        <button type="button" class="filter-pill" data-filter="skipped">رد شد</button>
      </div>

      <div class="adm-list" id="jobs"></div>
    </section>

    <!-- Users Panel -->
    <section class="glass-card adm-panel card-accent-top" id="panel-users">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon"><i class="fa-solid fa-users"></i></div>
          <div><h3>مدیریت کاربران</h3><p id="users-line">در حال بارگذاری...</p></div>
        </div>
      </div>
      <div class="adm-toolbar">
        <div class="input-wrap" style="width: 100%;">
          <i class="fa-solid fa-magnifying-glass field-icon"></i>
          <input class="form-control" id="user-q" inputmode="numeric" placeholder="جستجوی سریع بر اساس آیدی یا شماره دانشجویی..." autocomplete="off">
        </div>
      </div>
      <div class="adm-list" id="users"></div>
    </section>
  </div>
</main>

<!-- User Data Modal -->
<div class="adm-modal-bg" id="modal" aria-hidden="true">
  <div class="adm-modal" role="dialog" aria-modal="true">
    <div class="adm-modal-head">
      <h3 id="modal-title"><i class="fa-solid fa-user-gear"></i> جزئیات کاربر</h3>
      <button type="button" class="btn-icon-sm" id="modal-close" title="بستن پنجره"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="adm-modal-body" id="modal-body"></div>
  </div>
</div>

<div id="toast-container"></div>
<script src="assets/js/app.js"></script>
<script>
(function () {
  const CSRF = <?= json_encode(csrf_token()) ?>;
  const ST = {pending: 'در صف', running: 'در حال اجرا', done: 'انجام شد', failed: 'ناموفق', skipped: 'رد شد'};
  const RS = {done: 'کامل', partial: 'ناقص', skipped: 'بدون اولویت', no_program: 'برنامه نیست', auth_failed: 'خطای ورود', net_error: 'خطای شبکه'};
  const LBL = {id: 'شناسه', phone: 'تلفن', student_number: 'شماره دانشجویی', first_name: 'نام', last_name: 'نام خانوادگی', self_id: 'آیدی سلف',
               pizza_auto_enabled: 'پیتزای خودکار', sub_start: 'شروع اشتراک', created_at: 'زمان ثبت‌نام', last_run_at: 'آخرین اجرا', last_manual_run: 'آخرین اجرای دستی',
               dining_token_at: 'زمان دریافت توکن', failed_logins: 'ورود ناموفق', locked_until: 'قفل تا', priorities_updated_at: 'آخرین اولویت‌بندی'};
  let DATA = null;
  let currentJobFilter = '';

  const $ = (s) => document.querySelector(s);
  const $$ = (s) => document.querySelectorAll(s);

  function h(tag, cls, txt) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (txt !== undefined && txt !== null) e.textContent = txt;
    return e;
  }
  function digits(s) {
    return s.replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
  }
  async function api(a, extra) {
    const fd = new FormData();
    fd.append('csrf', CSRF);
    fd.append('a', a);
    Object.keys(extra || {}).forEach((k) => fd.append(k, extra[k]));
    try {
      const r = await fetch('admin.php', {method: 'POST', body: fd, credentials: 'same-origin'});
      if (r.status === 401) { location.reload(); return null; }
      return await r.json();
    } catch (e) {
      return {error: 'network'};
    }
  }
  function pill(status, label) {
    return h('span', 'status-pill ' + status, label);
  }
  function ago(sec) {
    if (sec < 60) return sec + ' ثانیه پیش';
    if (sec < 3600) return Math.floor(sec / 60) + ' دقیقه پیش';
    return Math.floor(sec / 3600) + ' ساعت پیش';
  }
  function stat(icon, color, label, value) {
    const c = h('div', 'stat-card');
    const i = h('div', 'stat-icon ' + color);
    i.appendChild(h('i', 'fa-solid ' + icon));
    const info = h('div', 'stat-info');
    info.appendChild(h('span', null, label));
    info.appendChild(h('strong', null, value));
    c.appendChild(i); c.appendChild(info);
    return c;
  }

  function renderOverview(d) {
    DATA = d;
    const c = d.counts;
    const total = c.pending + c.running + c.done + c.failed + c.skipped;
    const st = $('#stats');
    st.textContent = '';
    const hbColor = d.hb_age === null ? 'purple' : (d.hb_age <= 180 ? 'green' : 'rose');
    st.appendChild(stat('fa-heart-pulse', hbColor, 'آخرین اجرای کرون‌جاب', d.hb_age === null ? 'نامشخص' : ago(d.hb_age)));
    st.appendChild(stat('fa-list-check', 'cyan', 'صف هفته ' + d.week, c.done + ' از ' + total + ' انجام شد'));
    st.appendChild(stat('fa-triangle-exclamation', (c.failed ? 'rose' : 'purple'), 'در صف / ناموفق', (c.pending + c.running) + ' / ' + c.failed));
    st.appendChild(stat('fa-users', 'green', 'کاربران فعال', d.users_active + ' از ' + d.users.length));

    $('#week-line').textContent = 'هفته‌ی شروع ' + d.week + (d.enq_at ? ' · صف ساخته شد: ' + d.enq_at : '') + ' · ' + d.now;
    $('#probe-line').textContent = d.probe + (d.hb_age === null ? ' (هشدار: heartbeat برای cron ثبت نشده است)' : '');
    $('#log').textContent = d.log.length ? d.log.join('\n') : 'لاگی برای نمایش موجود نیست.';
    renderJobs();
    renderUsers();
  }

  function emptyMsg(box, txt) { 
    box.textContent = ''; 
    const emp = h('div', 'adm-empty');
    emp.innerHTML = `<i class="fa-solid fa-inbox" style="font-size: 2rem; margin-bottom: 10px; opacity: 0.5;"></i><div>${txt}</div>`;
    box.appendChild(emp); 
  }

  function renderJobs() {
    const box = $('#jobs');
    const rows = DATA.jobs.filter((j) => !currentJobFilter || j.status === currentJobFilter);
    if (!rows.length) return emptyMsg(box, DATA.jobs.length ? 'موردی با این فیلتر یافت نشد.' : 'هنوز صفی برای این هفته ساخته نشده است.');
    box.textContent = '';
    rows.forEach((j) => {
      const r = h('div', 'adm-row');
      r.appendChild(h('span', 'adm-id', '#' + j.uid));
      const g = h('div', 'grow');
      g.appendChild(h('div', 'adm-name', j.name || 'کاربر مهمان'));
      g.appendChild(h('div', 'adm-meta', (RS[j.result] || j.result || '') + (j.attempts ? ' · تلاش ' + j.attempts : '') + (j.at ? ' · ' + j.at : '')));
      r.appendChild(g);
      r.appendChild(pill(j.status, ST[j.status] || j.status));
      r.onclick = () => openUser(j.uid);
      box.appendChild(r);
    });
  }

  function renderUsers() {
    const box = $('#users');
    const q = digits($('#user-q').value.trim());
    const rows = DATA.users.filter((u) => !q || String(u.id) === q || u.sn.indexOf(q) !== -1);
    $('#users-line').textContent = rows.length + ' از کل ' + DATA.users.length + ' کاربر ثبت‌نام شده';
    if (!rows.length) return emptyMsg(box, 'کاربری با این مشخصات پیدا نشد.');
    box.textContent = '';
    rows.forEach((u) => {
      const r = h('div', 'adm-row');
      r.appendChild(h('span', 'adm-id', '#' + u.id));
      const g = h('div', 'grow');
      g.appendChild(h('div', 'adm-name', u.name));
      g.appendChild(h('div', 'adm-meta', u.last ? 'آخرین اجرا: ' + u.last : 'هنوز اجرای خودکاری نداشته است'));
      r.appendChild(g);
      r.appendChild(pill(u.active ? 'done' : 'failed', u.active ? u.days + ' روز مانده' : 'اشتراک منقضی'));
      r.onclick = () => openUser(u.id);
      box.appendChild(r);
    });
  }

  async function load() {
    const d = await api('overview');
    if (d && !d.error) renderOverview(d);
    else if (d) $('#week-line').textContent = 'خطا در دریافت اطلاعات سرور';
  }

  /* ======(Modal Management)====== */
  const modal = $('#modal');
  function closeModal() {
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
    $('#modal-body').textContent = '';
  }
  function section(title) {
    const w = h('div', 'adm-sec');
    w.appendChild(h('h4', null, title));
    const b = h('div', 'adm-sec-body');
    w.appendChild(b);
    return {w: w, b: b};
  }
  function kv(k, v, ltr) {
    const r = h('div', 'kv');
    r.appendChild(h('span', 'k', k));
    r.appendChild(h('span', 'v' + (ltr ? ' ltr' : ''), v === '' || v === null ? '—' : v));
    return r;
  }
  async function openUser(id) {
    const body = $('#modal-body');
    $('#modal-title').innerHTML = `<i class="fa-solid fa-user-gear"></i> جزئیات کاربر #${id}`;
    body.textContent = '';
    const loadingDiv = h('div', 'adm-empty');
    loadingDiv.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="font-size: 1.5rem; margin-bottom: 10px;"></i><div>در حال دریافت اطلاعات...</div>';
    body.appendChild(loadingDiv);
    
    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
    
    const d = await api('user', {id: id});
    body.textContent = '';
    if (!d || d.error) { 
      body.appendChild(h('div', 'adm-empty', 'خطا در دریافت اطلاعات کاربر از پایگاه داده.')); 
      return; 
    }

    let s = section('اطلاعات حساب کاربری');
    Object.keys(d.info).forEach((k) => s.b.appendChild(kv(LBL[k] || k, d.info[k], /^(phone|student_number|id)$/.test(k) || /_at$|_until$|_start$|_run$/.test(k))));
    body.appendChild(s.w);

    s = section('وضعیت اشتراک');
    if (d.sub) {
      const r = h('div', 'kv');
      r.appendChild(pill(d.sub.active ? 'done' : 'failed', d.sub.active ? 'اشتراک فعال' : 'اشتراک منقضی'));
      r.appendChild(h('span', 'v', d.sub.days + ' روز مانده · انقضا: ' + d.sub.expires));
      s.b.appendChild(r);
    } else s.b.appendChild(h('div', 'adm-empty', 'اطلاعات اشتراکی یافت نشد.'));
    body.appendChild(s.w);

    s = section('اولویت‌بندی غذاها');
    if (d.prio.length) {
      const ol = h('ol', 'adm-prio');
      d.prio.forEach((n) => ol.appendChild(h('li', null, n)));
      s.b.appendChild(ol);
    } else s.b.appendChild(h('div', 'adm-empty', 'کاربر هیچ غذایی را در اولویت قرار نداده است.'));
    body.appendChild(s.w);

    s = section('نتیجه آخرین اجرای رزرو');
    if (d.last) {
      const badgeWrap = h('div', 'kv');
      badgeWrap.appendChild(h('span', 'k', 'وضعیت کلی'));
      badgeWrap.appendChild(pill(d.last.status, RS[d.last.status] || d.last.status));
      s.b.appendChild(badgeWrap);
      
      if (d.last.lines && d.last.lines.length) {
        const pre = h('pre', 'adm-log', d.last.lines.join('\n'));
        s.b.appendChild(pre);
      }
    } else s.b.appendChild(h('div', 'adm-empty', 'تا کنون اجرایی ثبت نشده است.'));
    body.appendChild(s.w);

    s = section('سابقه صف‌های قبلی');
    if (d.hist.length) {
      d.hist.forEach((j) => {
        const r = h('div', 'kv');
        r.appendChild(pill(j.status, ST[j.status] || j.status));
        r.appendChild(h('span', 'v ltr', j.week + ' · ' + (RS[j.result] || j.result || '—') + ' · تلاش: ' + j.attempts + ' · ' + j.at));
        s.b.appendChild(r);
      });
    } else s.b.appendChild(h('div', 'adm-empty', 'سابقه صف وجود ندارد.'));
    body.appendChild(s.w);
  }

  $('#modal-close').onclick = closeModal;
  modal.addEventListener('click', (e) => { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeModal(); });
  $('#btn-refresh').onclick = load;

  $$('#job-filter-pills .filter-pill').forEach((btn) => {
    btn.onclick = () => {
      $$('#job-filter-pills .filter-pill').forEach((b) => b.classList.remove('active'));
      btn.classList.add('active');
      currentJobFilter = btn.dataset.filter;
      if (DATA) renderJobs();
    };
  });

  $('#user-q').oninput = () => DATA && renderUsers();
  
  $$('.adm-tab').forEach((t) => {
    t.onclick = () => {
      $$('.adm-tab').forEach((x) => x.classList.toggle('active', x === t));
      $('#panel-cron').classList.toggle('active', t.dataset.tab === 'cron');
      $('#panel-users').classList.toggle('active', t.dataset.tab === 'users');
    };
  });

  setInterval(() => { if (document.visibilityState === 'visible' && !modal.classList.contains('open')) load(); }, 60000);
  load();
})();
</script>

<?php endif; ?>
</body>
</html>