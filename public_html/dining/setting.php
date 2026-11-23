<?php
require dirname(__DIR__) . '/../foodapp/bootstrap.php';
$u = require_login();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = (string)($_POST['samad_password'] ?? '');
    if ($p === '') {
        $error = 'لطفاً رمز عبور جدید سماد را وارد کنید.';
    } elseif (rate_blocked('samad-fail:' . $u['id'], 5, 600) || rate_blocked('samad-fail-ip:' . client_ip(), 10, 3600)) {
        $error = 'تعداد تلاش‌های ناموفق زیاد است. چند دقیقه بعد دوباره امتحان کنید.';
    } else {
        set_time_limit(60);
        session_write_close();
        try {
            $t = dining_login($u['student_number'], $p);
            db()->prepare('UPDATE users SET samad_password_enc = ?, dining_token_enc = ?, dining_token_at = ? WHERE id = ?')
                ->execute([enc_secret($p), enc_secret($t), utc_now(), $u['id']]);
            redirect('dashboard.php?samad=1');
        } catch (DiningAuthError $e) {
            rate_hit('samad-fail:' . $u['id']);
            rate_hit('samad-fail-ip:' . client_ip());
            $error = 'ورود به سماد با این رمز ناموفق بود: ' . $e->getMessage();
        } catch (DiningNetError $e) {
            $error = 'در حال حاضر امکان اتصال به سماد وجود ندارد. دقایقی دیگر تلاش کنید.';
        }
    }
}
page_top('تنظیمات', $u);
?>

<?php if ($error): ?>
  <div data-toast-msg="<?= esc($error) ?>" data-toast-type="error"></div>
<?php endif; ?>

<div style="max-width:640px;margin:0 auto">
  <div class="glass-card card-accent-top">
    <div class="card-header">
      <div class="card-title">
        <div class="card-title-icon"><i class="fa-solid fa-key"></i></div>
        <div>
          <h2>به‌روزرسانی رمز عبور سامانه سماد</h2>
          <p>در صورت تغییر رمز خود در سایت سلف، رمز جدید را اینجا ثبت کنید تا ربات متوقف نشود.</p>
        </div>
      </div>
    </div>

    <div class="reservation-window" style="margin-bottom:22px">
      <div class="res-row">
        <span style="color:var(--text-secondary)">شماره دانشجویی متصل:</span>
        <strong><?= esc($u['student_number']) ?></strong>
      </div>
      <div class="res-row res-new">
        <span style="color:var(--text-secondary)">استاندارد ذخیره‌سازی:</span>
        <span class="res-badge reserved-now">رمزنگاری شده با AES-256-GCM</span>
      </div>
    </div>

    <form method="post" autocomplete="off" data-loading>
      <?= csrf_field() ?>
      <div class="form-group">
        <label class="form-label">رمز عبور جدید سماد (قبل از ذخیره تست می‌شود)</label>
        <div class="input-wrap">
          <i class="fa-solid fa-lock field-icon"></i>
          <input class="form-control" type="password" name="samad_password" placeholder="رمز جدید خود در سامانه سماد را وارد کنید" required>
          <button type="button" class="toggle-pass"><i class="fa-solid fa-eye"></i></button>
        </div>
      </div>

      <button type="submit" class="btn-gradient">
        <i class="fa-solid fa-shield-check"></i> اعتبارسنجی و ذخیره رمز جدید
      </button>
    </form>
  </div>
</div>

<?php page_bottom(); ?>