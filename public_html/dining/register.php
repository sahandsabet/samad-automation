<?php
require dirname(__DIR__) . '/../foodapp/bootstrap.php';
if (current_user()) redirect('dashboard.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $phone  = normalize_digits(trim($_POST['phone'] ?? ''));
    $sn     = normalize_digits(trim($_POST['student_number'] ?? ''));
    $samad  = (string)($_POST['samad_password'] ?? '');
    $sitepw = (string)($_POST['site_password'] ?? '');
    $sitepwConfirm = (string)($_POST['site_password_confirm'] ?? '');

    if (!preg_match('/^09\d{9}$/', $phone))      $error = 'تلفن باید ۱۱ رقم و با 09 شروع شود.';
    elseif (mb_strlen($sitepw) < 8)               $error = 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
    elseif ($sitepw !== $sitepwConfirm)           $error = 'رمز عبور و تکرار آن با هم برابر نیستند.';
    elseif (!preg_match('/^\d{6,12}$/', $sn))     $error = 'شماره دانشجویی وارد شده معتبر نیست.';
    elseif ($samad === '')                        $error = 'رمز عبور سامانه سماد را وارد کنید.';
    elseif (rate_blocked('reg-fail-ip:' . client_ip(), 10, 3600)
         || rate_blocked('reg-fail-sn:' . $sn, 5, 3600)
         || rate_blocked('reg-all', 200, 3600))   $error = 'تعداد تلاش‌ها زیاد است. بعد از مدتی دوباره امتحان کنید.';
    else {
        $verified = false;
        rate_hit('reg-all');
        set_time_limit(60);
        session_write_close();   // Session lock during connecting to Samad
        try {
            $tok = dining_login($sn, $samad);
            $profile = dining_fetch_profile($tok);
            $verified = true;
        } catch (DiningAuthError $e) {
            rate_hit('reg-fail-ip:' . client_ip());
            rate_hit('reg-fail-sn:' . $sn);
            $error = 'ورود به سماد با این مشخصات ناموفق بود.';
        } catch (DiningNetError $e) {
            app_log('register verify net error: ' . $e->getMessage());
            $error = 'در حال حاضر امکان اتصال به سرور سماد وجود ندارد. چند دقیقه دیگر تلاش کنید.';
        }

        if ($verified) {
            session_start();
            try {
                $st = db()->prepare(
                    'INSERT INTO users (phone, student_number, first_name, last_name, self_id, password_hash, samad_password_enc, dining_token_enc, dining_token_at, sub_start, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)'
                );
                $st->execute([
                    $phone,
                    $sn,
                    $profile['first_name'],
                    $profile['last_name'],
                    $profile['self_id'],
                    password_hash($sitepw, PASSWORD_DEFAULT),
                    enc_secret($samad),
                    enc_secret($tok),
                    utc_now(),
                    utc_now(time() - cfg('trial_offset_days') * 86400),
                    utc_now(),
                ]);
                session_regenerate_id(true);
                $_SESSION['uid']  = (int)db()->lastInsertId();
                $_SESSION['born'] = time();
                redirect('dashboard.php');
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) == 1062) {
                    $error = 'این تلفن یا شماره دانشجویی قبلا ثبت شده است.';
                } else {
                    app_log('register db error: ' . $e->getMessage());
                    $error = 'خطای داخلی سرور. لطفاً مجدداً تلاش کنید.';
                }
            }
        }
    }
}
page_top('ثبت‌نام', null, true);
?>

<?php if ($error): ?>
  <div data-toast-msg="<?= esc($error) ?>" data-toast-type="error"></div>
<?php endif; ?>

<div class="auth-split-wrapper">
  <!-- SignUp Form -->
  <div class="auth-form-side">
    <div class="auth-box">
      <div class="brand-logo" style="margin-bottom:24px">
        <img src="assets/img/logo.png" alt="logo" class="brand-logo-img">
        <div class="brand-text">سورن | <span>سماد</span></div>
      </div>

      <div class="glass-card card-accent-top">
        <div class="card-header">
          <div class="card-title">
            <div>
              <h2>ساخت حساب کاربری جدید</h2>
              <p>اطلاعات سماد شما هنگام ثبت‌نام به صورت آنی اعتبارسنجی می‌شود.</p>
            </div>
          </div>
        </div>

        <form method="post" autocomplete="off" id="register-form" data-loading>
          <?= csrf_field() ?>

          <!-- Phone and Password -->
          <div id="reg-step-1">
            <div class="form-group">
              <label class="form-label">شماره تلفن همراه</label>
              <div class="input-wrap">
                <i class="fa-solid fa-mobile-screen field-icon"></i>
                <input class="form-control" id="reg-phone" name="phone" inputmode="numeric" placeholder="مثلا 09123456789" required value="<?= esc($_POST['phone'] ?? '') ?>">
              </div>
            </div>

            <div class="form-group">
              <label class="form-label">رمز عبور اختصاصی این سایت</label>
              <div class="input-wrap">
                <i class="fa-solid fa-lock field-icon"></i>
                <input class="form-control" id="reg-pass" type="password" name="site_password" placeholder="رمز عبور (حداقل ۸ کاراکتر)" required minlength="8">
                <button type="button" class="toggle-pass"><i class="fa-solid fa-eye"></i></button>
              </div>
            </div>

            <div class="form-group">
              <label class="form-label">تکرار رمز عبور سایت</label>
              <div class="input-wrap">
                <i class="fa-solid fa-lock field-icon"></i>
                <input class="form-control" id="reg-pass-confirm" type="password" name="site_password_confirm" placeholder="رمز عبور را مجددا وارد کنید" required minlength="8">
                <button type="button" class="toggle-pass"><i class="fa-solid fa-eye"></i></button>
              </div>
            </div>

            <button type="button" id="btn-next-step" class="btn-gradient">
              <i class="fa-solid fa-arrow-left"></i> ادامه ثبت‌نام
            </button>
          </div>

          <!-- Student ID and Samad Password -->
          <div id="reg-step-2" style="display:none">
            <div class="form-group">
              <label class="form-label">شماره دانشجویی</label>
              <div class="input-wrap">
                <i class="fa-solid fa-graduation-cap field-icon"></i>
                <input class="form-control" id="reg-sn" name="student_number" inputmode="numeric" placeholder="شماره دانشجویی سماد" value="<?= esc($_POST['student_number'] ?? '') ?>">
              </div>
            </div>

            <div class="form-group">
              <label class="form-label">رمز عبور سامانه سماد</label>
              <div class="input-wrap">
                <i class="fa-solid fa-key field-icon"></i>
                <input class="form-control" id="reg-samad" type="password" name="samad_password" placeholder="رمز ورود به سایت تغذیه سماد">
                <button type="button" class="toggle-pass"><i class="fa-solid fa-eye"></i></button>
              </div>
            </div>

            <button type="submit" class="btn-gradient">
              <i class="fa-solid fa-user-plus"></i> اتصال به سماد و ثبت نام
            </button>

            <button type="button" id="btn-prev-step" class="btn-secondary-outline">
              <i class="fa-solid fa-arrow-right"></i> بازگشت و ویرایش اطلاعات
            </button>
          </div>
        </form>

        <div style="margin-top:18px;padding-top:14px;border-top:1px solid var(--border-subtle);text-align:center;font-size:0.9rem;color:var(--text-secondary)">
          قبلاً ثبت‌نام کرده‌اید؟ <a href="login.php" style="font-weight:700">ورود مجدد</a>
        </div>
      </div>
    </div>
  </div>

  <!-- Show Case Side -->
  <div class="auth-showcase-side">
    <div class="auth-showcase-content">
      <h2 style="font-size:1.75rem;font-weight:800;margin-bottom:12px;line-height:1.4">شروع سریع با اشتراک هدیه رایگان</h2>
      <p style="color:var(--text-secondary);font-size:0.96rem">
        بلافاصله پس از ثبت‌نام، دوره آزمایشی رایگان برای شما فعال می‌شود تا عملکرد دقیق رزرو خودکار را بدون هیچ هزینه‌ای تجربه کنید.
      </p>

      <div class="showcase-features">
        <div class="feature-row">
          <i class="fa-solid fa-shield-halved"></i>
          <div>
            <strong>رمزنگاری قوی اطلاعات</strong>
            <div style="font-size:0.85rem;color:var(--text-secondary)">تمامی اطلاعات شما به صورت رمزنگاری شده و کاملا محرمانه نگه‌داری می‌شوند.</div>
          </div>
        </div>
        <div class="feature-row feature-danger">
          <i class="fa-solid fa-bell"></i>
          <div>
            <strong>سیستم شفاف رزرو خودکار</strong>
            <div style="font-size:0.85rem;color:var(--text-secondary)">برای اطمینان خاطر، توصیه می‌شود رمز عبور سماد را جای دیگری استفاده نکنید.</div>
          </div>
        </div>
      </div>
    </div>

    <div style="position:relative;z-index:2;font-size:0.82rem;color:var(--text-secondary)">
      © طراحی شده توسط سورن | تمامی حقوق محفوظ است.
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const step1 = document.getElementById('reg-step-1');
  const step2 = document.getElementById('reg-step-2');
  const btnNext = document.getElementById('btn-next-step');
  const btnPrev = document.getElementById('btn-prev-step');

  const phoneInput = document.getElementById('reg-phone');
  const passInput = document.getElementById('reg-pass');
  const confirmInput = document.getElementById('reg-pass-confirm');
  const snInput = document.getElementById('reg-sn');
  const samadInput = document.getElementById('reg-samad');

  function toEnglishDigits(str) {
    return str.replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
              .replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
  }

  btnNext.addEventListener('click', function () {
    const phone = toEnglishDigits(phoneInput.value.trim());
    const pass = passInput.value;
    const confirm = confirmInput.value;

    if (!/^09\d{9}$/.test(phone)) {
      window.showToast('شماره باید ۱۱ رقم باشد و با 09 شروع شود.', 'error');
      phoneInput.focus();
      return;
    }
    if (pass.length < 8) {
      window.showToast('رمز عبور باید حداقل ۸ کاراکتر باشد.', 'error');
      passInput.focus();
      return;
    }
    if (pass !== confirm) {
      window.showToast('رمز عبور و تکرار آن مطابقت ندارند.', 'error');
      confirmInput.focus();
      return;
    }

    step1.style.display = 'none';
    step2.style.display = 'block';
    snInput.setAttribute('required', 'required');
    samadInput.setAttribute('required', 'required');
    snInput.focus();
  });

  btnPrev.addEventListener('click', function () {
    step2.style.display = 'none';
    step1.style.display = 'block';
    snInput.removeAttribute('required');
    samadInput.removeAttribute('required');
  });
});
</script>

<?php page_bottom(true); ?>