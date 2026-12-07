<?php
require dirname(__DIR__) . '/../foodapp/bootstrap.php';
$u = require_login();

$toastMsg = $toastType = '';
$importantBanner = '';
$weekStart = next_saturday_ymd();

if (isset($_GET['samad'])) {
    $toastMsg = 'رمز سامانه سماد با موفقیت به‌روزرسانی شد.';
    $toastType = 'success';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? 'save';
    if ($action === 'toggle_pizza_auto') {
        $enabled = ((string)($_POST['pizza_auto_enabled'] ?? '0') === '1') ? 1 : 0;
        if ($enabled && !sub_active($u)) {
            $toastMsg = 'برای فعال‌سازی این قابلیت ابتدا اشتراک را تمدید کنید.';
            $toastType = 'error';
        } else {
            db()->prepare('UPDATE users SET pizza_auto_enabled = ? WHERE id = ?')->execute([$enabled, $u['id']]);
            $u = reload_user((int)$u['id']);
            $toastMsg = $enabled
                ? 'جایگزینی خودکار پیتزا فعال شد.'
                : 'جایگزینی خودکار پیتزا غیرفعال شد.';
            $toastType = 'success';
        }
    } elseif (!sub_active($u)) {
        $toastMsg = 'اشتراک شما منقضی شده است. ابتدا اشتراک را تمدید کنید.';
        $toastType = 'error';
    } elseif ($action === 'run_now') {
        $claim = db()->prepare('UPDATE users SET last_manual_run = ? WHERE id = ? AND (last_manual_run IS NULL OR last_manual_run < ?)');
        $claim->execute([utc_now(), $u['id'], utc_now(time() - 60)]);
        if ($claim->rowCount() === 0) {
            $toastMsg = 'در هر ۶۰ ثانیه فقط یک بار امکان اجرای دستی وجود دارد.';
            $toastType = 'error';
        } else {
            set_time_limit(120);
            session_write_close();
            run_user_job($u, $weekStart);
            $u = reload_user((int)$u['id']);
            $importantBanner = 'رزرو دستی برای هفته منتهی به ' . esc($weekStart) . ' اجرا شد. جزئیات کامل در پنجره وضعیت زیر ثبت شده است.';
        }
    } elseif ($action === 'save_reservation_days') {
        $days = $_POST['reservation_days'] ?? [];
        if (!is_array($days) || !save_user_reservation_days((int)$u['id'], $days)) {
            $toastMsg = 'تنظیم روزها ذخیره نشد. حداقل یک روز را انتخاب کنید؛ در صورت تداوم خطا صفحه را رفرش کنید.';
            $toastType = 'error';
        } else {
            $toastMsg = 'روزهای مجاز رزرو با موفقیت ذخیره شد.';
            $toastType = 'success';
        }
    } else {
        if (!is_array($_POST['order'] ?? null) || !save_priorities((int)$u['id'], $_POST['order'])) {
            $toastMsg = 'لیست اولویت‌ها نامعتبر بود. صفحه را رفرش کنید و دوباره امتحان کنید.';
            $toastType = 'error';
        } else {
            $toastMsg = 'چینش جدید اولویت‌ها با موفقیت ذخیره شد.';
            $toastType = 'success';
        }
    }
}

$foods  = user_food_order((int)$u['id']);
$reservationDays = user_reservation_days((int)$u['id']);
$active = sub_active($u);
$pizzaAutoEnabled = !empty($u['pizza_auto_enabled']);
$daysLeft = sub_days_left($u);
$last   = $u['last_run_result'] ? json_decode($u['last_run_result'], true) : null;
$labels = [
    'done'        => 'رزرو کامل انجام شد',
    'partial'     => 'بعضی وعده‌ها رزرو نشد',
    'no_program'  => 'برنامه غذایی منتشر نشده',
    'skipped'     => 'رد شد',
    'auth_failed' => 'خطا در ورود به سماد',
    'net_error'   => 'خطای ارتباط با سماد',
];

page_top('داشبورد', $u);
?>

<?php if ($toastMsg): ?>
  <div data-toast-msg="<?= esc($toastMsg) ?>" data-toast-type="<?= esc($toastType) ?>"></div>
<?php endif; ?>

<?php if (!$active): ?>
  <div class="important-alert alert-danger">
    <div style="display:flex;align-items:center;gap:12px">
      <i class="fa-solid fa-triangle-exclamation" style="font-size:1.3rem"></i>
      <div>
        <strong>اشتراک شما به پایان رسیده است</strong>
        <div style="font-size:0.88rem;opacity:0.9">ربات رزرو خودکار تا زمان تمدید اشتراک برای حساب شما متوقف شده است.</div>
      </div>
    </div>
    <a href="subscription.php" class="btn-gradient" style="width:auto;padding:10px 20px">تمدید اشتراک</a>
  </div>
<?php endif; ?>

<?php if ($importantBanner): ?>
  <div class="important-alert alert-success">
    <div style="display:flex;align-items:center;gap:12px">
      <i class="fa-solid fa-circle-check" style="font-size:1.3rem"></i>
      <div>
        <strong>عملیات رزرو دستی تکمیل شد</strong>
        <div style="font-size:0.88rem;opacity:0.9"><?= $importantBanner ?></div>
      </div>
    </div>
  </div>
<?php endif; ?>

<!-- System Status Bar -->
<section class="stats-grid">
  <div class="stat-card">
    <div class="stat-icon <?= $active ? 'green' : 'rose' ?>">
      <i class="fa-solid fa-star-half-stroke"></i>
    </div>
    <div class="stat-info">
      <span>وضعیت اشتراک</span>
      <strong><?= $active ? $daysLeft . ' روز باقی‌مانده' : 'منقضی شده' ?></strong>
    </div>
  </div>

  <div class="stat-card">
    <div class="stat-icon cyan">
      <i class="fa-solid fa-calendar-week"></i>
    </div>
    <div class="stat-info">
      <span>هفته هدف رزرو</span>
      <strong>از <?= esc($weekStart) ?></strong>
    </div>
  </div>

  <div class="stat-card">
    <div class="stat-icon purple">
      <i class="fa-solid fa-robot"></i>
    </div>
    <div class="stat-info">
      <span>وضعیت آخرین اجرا</span>
      <strong><?= $last ? esc($labels[$last['status']] ?? $last['status']) : 'در انتظار اولین اجرا' ?></strong>
    </div>
  </div>

  <div class="stat-card">
    <div class="stat-icon cyan">
      <i class="fa-solid fa-clock-rotate-left"></i>
    </div>
    <div class="stat-info">
      <span>زمان آخرین بررسی</span>
      <strong><?= !empty($u['last_run_at']) ? esc(date('Y-m-d H:i', strtotime($u['last_run_at'] . ' UTC'))) : 'ثبت نشده' ?></strong>
    </div>
  </div>
</section>

<div class="dashboard-grid">
  <!-- Right Column | Food Priorities -->
  <div class="dashboard-col">
    <div class="glass-card card-accent-top grow-card">
      <form method="post" class="priority-form" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">

        <div class="card-header">
          <div class="card-title">
            <div class="card-title-icon"><i class="fa-solid fa-arrow-down-1-9"></i></div>
            <div>
              <h2>اولویت‌بندی انتخاب غذا</h2>
              <p>غذاها را نگه دارید و بکشید؛ بالاترین گزینه بیشترین اولویت رزرو را دارد.</p>
            </div>
          </div>

          <button type="submit" class="btn-gradient btn-header-save" <?= $active ? '' : 'disabled' ?>>
            <i class="fa-solid fa-floppy-disk"></i> ثبت تغییرات
          </button>
        </div>

        <ol id="priority-list" class="priority-list" style="margin-bottom:0">
          <?php foreach ($foods as $f): ?>
            <li class="priority-item" draggable="true">
              <i class="fa-solid fa-grip-vertical drag-handle"></i>
              <span class="food-name"><?= esc($f['name']) ?></span>
              <input type="hidden" name="order[]" value="<?= (int)$f['id'] ?>">
              <div class="order-controls">
                <button type="button" class="btn-icon-sm up" title="انتقال به بالا"><i class="fa-solid fa-chevron-up"></i></button>
                <button type="button" class="btn-icon-sm down" title="انتقال به پایین"><i class="fa-solid fa-chevron-down"></i></button>
              </div>
            </li>
          <?php endforeach; ?>
        </ol>
      </form>
    </div>
  </div>

  <!-- Left Column | Reserve Options -->
  <div class="dashboard-col">
    <!-- Reserve Status -->
    <div class="glass-card grow-card">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon" style="color:#34d399;background:rgba(16,185,129,0.14);border-color:rgba(16,185,129,0.28)">
            <i class="fa-solid fa-list-check"></i>
          </div>
          <div>
            <h3>وضعیت رزروها و آخرین اجرا</h3>
            <p><?= !empty($u['last_run_at']) ? 'به‌روزرسانی شده در ' . esc(date('Y-m-d H:i', strtotime($u['last_run_at'] . ' UTC'))) : 'هنوز گزارشی ثبت نشده است' ?></p>
          </div>
        </div>
        <?php if ($last): ?>
          <span class="status-pill <?= esc($last['status']) ?>">
            <?= esc($labels[$last['status']] ?? $last['status']) ?>
          </span>
        <?php endif; ?>
      </div>

      <div class="reservation-window">
        <?php if ($last && !empty($last['lines'])): ?>
          <?php foreach ($last['lines'] as $line):
            $parts = explode(':', $line, 2);
            $dayTitle = trim($parts[0] ?? $line);
            $resultText = trim($parts[1] ?? '');

            $rowClass = '';
            $badgeClass = 'reserved-prev';
            if (mb_strpos($resultText, 'رزرو شد') !== false && mb_strpos($resultText, 'قبلا') === false) {
                $rowClass = 'res-new';
                $badgeClass = 'reserved-now';
            } elseif (mb_strpos($resultText, 'نشد') !== false || mb_strpos($resultText, 'خطا') !== false) {
                $rowClass = 'res-warn';
                $badgeClass = 'reserved-fail';
            }
          ?>
            <div class="res-row <?= $rowClass ?>">
              <div class="res-day-info">
                <span class="res-dot"></span>
                <span class="res-meta"><?= esc($dayTitle) ?></span>
              </div>
              <?php if ($resultText !== ''): ?>
                <span class="res-badge <?= $badgeClass ?>"><?= esc($resultText) ?></span>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php else: ?>
          <div style="text-align:center;padding:40px 20px;color:var(--text-secondary)">
            <i class="fa-solid fa-calendar-day" style="font-size:2.2rem;margin-bottom:12px;opacity:0.5"></i>
            <p>هنوز هیچ گزارش رزروی برای حساب شما ثبت نشده است. با انتشار برنامه غذایی یا کلیک روی «اجرای فوری»، وضعیت روزهای هفته اینجا نمایش داده می‌شود.</p>
          </div>
        <?php endif; ?>
      </div>
    </div>
    
    <!-- Manual Run -->
    <div class="glass-card card-accent-top">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon" style="color:#22d3ee;background:rgba(6,182,212,0.14);border-color:rgba(6,182,212,0.28)">
            <i class="fa-solid fa-gears"></i>
          </div>
          <div>
            <h3>رزرو دستی هفته آینده (از <?= esc($weekStart) ?>)</h3>
            <p>ربات به صورت خودکار برنامه را چک می‌کند، اما در صورت نیاز می‌توانید همین الان اجرا کنید.</p>
          </div>
        </div>
      </div>

      <form method="post" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="run_now">
        <button type="submit" class="btn-gradient btn-cyan" <?= $active ? '' : 'disabled' ?>>
          <i class="fa-solid fa-play"></i> اجرای فوری رزرو هفته آینده
        </button>
      </form>
    </div>
    
    <!-- Preferred Reservation Days -->
    <div class="glass-card card-accent-top">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon" style="color:#34d399;background:rgba(16,185,129,0.14);border-color:rgba(16,185,129,0.28)">
            <i class="fa-solid fa-calendar-check"></i>
          </div>
          <div>
            <h3>انتخاب روزهای دریافت غذا</h3>
            <p>فقط روزهای انتخاب‌شده برای شما رزرو می‌شوند.</p>
          </div>
        </div>
      </div>

      <form method="post" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_reservation_days">
        <div class="reservation-days-grid">
          <?php foreach ([0 => 'شنبه', 1 => 'یکشنبه', 2 => 'دوشنبه', 3 => 'سه‌شنبه', 4 => 'چهارشنبه'] as $dayIndex => $dayName): ?>
            <label class="reservation-day-option">
              <input type="checkbox" name="reservation_days[]" value="<?= $dayIndex ?>" <?= in_array($dayIndex, $reservationDays, true) ? 'checked' : '' ?>>
              <span class="reservation-day-check" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
              <span class="reservation-day-name"><?= esc($dayName) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <p class="reservation-days-note">این انتخاب برای رزرو خودکار و اجرای فوری اعمال می‌شود. حداقل یک روز را انتخاب کنید.</p>
        <button type="submit" class="btn-gradient btn-emerald" <?= $active ? '' : 'disabled' ?>>
          <i class="fa-solid fa-floppy-disk"></i> ذخیره روزهای انتخابی
        </button>
      </form>
    </div>

    <!-- Optional Pizza Auto-Switch -->
    <div class="glass-card card-accent-top">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon" style="color:#f97316;background:rgba(249,115,22,0.14);border-color:rgba(249,115,22,0.28)">
            <i class="fa-solid fa-pizza-slice"></i>
          </div>
          <div>
            <h3>جایگزینی خودکار غذا با پیتزا</h3>
            <p>در صورت باز شدن پیتزا، غذای ناهار همان روز با پیتزا جایگزین می‌شود.</p>
          </div>
        </div>
        <span class="status-pill <?= $pizzaAutoEnabled ? 'done' : 'failed' ?>">
          <?= $pizzaAutoEnabled ? 'فعال' : 'غیرفعال' ?>
        </span>
      </div>

      <form method="post" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="toggle_pizza_auto">
        <input type="hidden" name="pizza_auto_enabled" value="0">
        <label class="reservation-day-option" style="display:flex;align-items:center;gap:12px;padding:14px 16px;margin-bottom:14px">
          <input type="checkbox" name="pizza_auto_enabled" value="1" <?= $pizzaAutoEnabled ? 'checked' : '' ?>>
          <span class="reservation-day-check" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
          <span class="reservation-day-name">فعال‌سازی بررسی و رزرو خودکار پیتزا</span>
        </label>
        <p class="reservation-days-note">
          این فرایند کاملاً جدا از رزرو اصلی است و فقط پس از پایان همه رزروهای اصلی شروع می‌شود.
          بررسی در روزهای شنبه تا چهارشنبه انجام می‌شود و از پنجشنبه متوقف خواهد شد.
          در صورت باز شدن پیتزا، رزرو ناهار همان روز حذف و پیتزا جایگزین می‌شود.
        </p>
        <button type="submit" class="btn-gradient btn-emerald" <?= ($active || $pizzaAutoEnabled) ? '' : 'disabled' ?>>
          <i class="fa-solid fa-floppy-disk"></i> ذخیره وضعیت پیتزا
        </button>
      </form>
    </div>

    <!-- System Guide -->
    <div class="glass-card">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon" style="color:#96c93d;background:rgba(150, 201, 61, 0.15);border-color:rgba(150, 201, 61, 0.3)">
            <i class="fa-solid fa-book"></i>
          </div>
          <div>
            <h3>مراحل کار سامانه</h3>
            <p>راهنمای گام‌به‌گام استفاده از سامانه رزرو سماد</p>
          </div>
        </div>
      </div>

      <div class="steps-container">
        <div class="step-item">
          <div class="step-number">۱</div>
          <div class="step-content">
            <strong>تنظیم اولویت غذاها</strong>
            <p>غذاها را در بخش اولویت‌بندی مرتب کنید تا سیستم در زمان رزرو به ترتیب سلیقه شما عمل کند.</p>
          </div>
        </div>

        <div class="step-item">
          <div class="step-number">۲</div>
          <div class="step-content">
            <strong>پایش خودکار سماد</strong>
            <p>به محض انتشار برنامه غذایی هفته آینده در سامانه دانشگاه، ربات به صورت خودکار فعال می‌شود.</p>
          </div>
        </div>

        <div class="step-item">
          <div class="step-number">۳</div>
          <div class="step-content">
            <strong>رزرو نهایی و گزارش‌گیری</strong>
            <p>وعده‌های غذایی رزرو شده و وضعیت اجرایی تک‌تک روزها در داشبورد به شما نمایش داده می‌شود.</p>
          </div>
        </div>
        
        <div class="step-item">
          <div class="step-number" style="color:#EB0000;background:rgba(235, 0, 0, 0.15);border-color:rgba(235, 0, 0, 0.3)">⚠</div>
          <div class="step-content">
            <strong>استفاده از اعتبار سماد</strong>
            <p>برای رزرو غذا، داشتن اعتبار کافی در سامانه سماد در زمان باز شدن برنامه هفتگی مورد نیاز است.</p>
          </div>
        </div>
      </div>
    </div>
    
    <!-- Support -->
    <div class="glass-card">
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon" style="color:#22d3ee;background:rgba(6,182,212,0.14);border-color:rgba(6,182,212,0.28)">
            <i class="fa-solid fa-phone"></i>
          </div>
          <div>
            <h3>نیاز به کمک دارید؟</h3>
          </div>
        </div>
      </div>
      <p>برای پشتیبانی به dining@serein.ir ایمیل بزنید.</p>
    </div>
  </div>
</div>

<?php page_bottom(); ?>