<?php
require dirname(__DIR__) . '/../foodapp/bootstrap.php';
if (current_user()) redirect('dashboard.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = substr(normalize_digits(trim($_POST['identifier'] ?? '')), 0, 40);
    $pw = (string)($_POST['password'] ?? '');

    // IP Limit
    $ip   = client_ip();
    $kIp  = 'login-ip:' . $ip;
    $kAcc = 'login:' . $ip . ':' . $id;

    if (rate_blocked($kIp, 30, 900) || rate_blocked($kAcc, 5, 900)) {
        $error = 'به خاطر تلاش‌های ناموفق زیاد، چند دقیقه صبر کنید.';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE phone = ? OR student_number = ? LIMIT 1');
        $st->execute([$id, $id]);
        $u = $st->fetch();

        // Delay to pretend user exists
        $dummyHash = '$2b$10$jZQhHJh3c0L.ls5mC71ZtOeHtztZ4sATQML8sxb2jvs9c2R22ho0u';
        $okPw = password_verify($pw, $u ? $u['password_hash'] : $dummyHash);

        if ($u && $okPw) {
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
            }
            session_regenerate_id(true);
            $_SESSION['uid']  = (int)$u['id'];
            $_SESSION['born'] = time();
            redirect('dashboard.php');
        } else {
            rate_hit($kIp);
            rate_hit($kAcc);
            $error = 'شماره دانشجویی/تلفن یا رمز عبور اشتباه است.';
        }
    }
}
page_top('ورود', null, true);
?>

<?php if ($error): ?>
  <div data-toast-msg="<?= esc($error) ?>" data-toast-type="error"></div>
<?php endif; ?>

<div class="auth-split-wrapper">
  <!-- Login Form -->
  <div class="auth-form-side">
    <div class="auth-box">
      <div class="brand-logo" style="margin-bottom:28px">
        <img src="assets/img/logo.png" alt="logo" class="brand-logo-img">
        <div class="brand-text">سورن | <span>سماد</span></div>
      </div>

      <div class="glass-card card-accent-top">
        <div class="card-header">
          <div class="card-title">
            <div>
              <h2>ورود به پنل کاربری</h2>
              <p>برای مدیریت اولویت‌های غذایی و مشاهده وضعیت رزرو وارد شوید.</p>
            </div>
          </div>
        </div>

        <form method="post" data-loading>
          <?= csrf_field() ?>
          <div class="form-group">
            <label class="form-label">شماره تلفن یا شماره دانشجویی</label>
            <div class="input-wrap">
              <i class="fa-solid fa-user field-icon"></i>
              <input class="form-control" name="identifier" inputmode="numeric" placeholder="مثلا 402243000 یا 09123456789" required>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">رمز عبور سایت</label>
            <div class="input-wrap">
              <i class="fa-solid fa-lock field-icon"></i>
              <input class="form-control" type="password" name="password" placeholder="رمز عبور خود را وارد کنید" required>
              <button type="button" class="toggle-pass"><i class="fa-solid fa-eye"></i></button>
            </div>
          </div>

          <button type="submit" class="btn-gradient">
            <i class="fa-solid fa-arrow-right-to-bracket"></i> ورود به داشبورد
          </button>
        </form>

        <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--border-subtle);text-align:center;font-size:0.9rem;color:var(--text-secondary)">
          هنوز حساب کاربری ندارید؟ <a href="register.php" style="font-weight:700">ثبت‌نام رایگان</a>
        </div>
      </div>
    </div>
  </div>

  <!-- Show Case Side -->
  <div class="auth-showcase-side">
    <div class="auth-showcase-content">
      <h2 style="font-size:1.75rem;font-weight:800;margin-bottom:12px;line-height:1.4">رزرو خودکار غذای دانشگاه، بدون وقفه</h2>
      <p style="color:var(--text-secondary);font-size:0.96rem">
        دیگر نگران جا ماندن از رزرو غذاهای سلف نباشید. سیستم هوشمند سورن به محض انتشار برنامه هفته آینده در سامانه سماد، وعده‌های مورد علاقه شما را رزرو می‌کند.
      </p>
      <div class="showcase-features">
        <div class="feature-row">
          <i class="fa-solid fa-list-check"></i>
          <div>
            <strong>اولویت‌بندی هوشمند غذاها</strong>
            <div style="font-size:0.85rem;color:var(--text-secondary)">کافیست یک بار غذاهای محبوب خود را مرتب کنید تا سیستم بهترین گزینه را انتخاب کند.</div>
          </div>
        </div>
        <div class="feature-row">
          <i class="fa-solid fa-clock"></i>
          <div>
            <strong>رزرو آنی غذا بدون وقفه</strong>
            <div style="font-size:0.85rem;color:var(--text-secondary)">به محض انتشار برنامه غذایی در سامانه سماد، غذاهای شما به صورت خودکار رزرو می‌شوند.</div>
          </div>
        </div>
      </div>
    </div>

    <div style="position:relative;z-index:2;font-size:0.82rem;color:var(--text-secondary)">
      © طراحی شده توسط سورن | تمامی حقوق محفوظ است.
    </div>
  </div>
</div>

<?php page_bottom(true); ?>