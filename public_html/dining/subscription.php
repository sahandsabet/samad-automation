<?php
require dirname(__DIR__) . '/../foodapp/bootstrap.php';
require dirname(__DIR__) . '/../foodapp/payment.php';
$u = require_login();

$payMode  = (string)cfg('payment_mode');
$priceTmn = (int)(((int)($CFG['price_rial'] ?? 0)) / 10);
$toAcc    = (string)($CFG['credit_transfer_to'] ?? '');

$toastMsg = $toastType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($payMode === 'free') {
        renew_subscription((int)$u['id'], 'free', 0, null);
        redirect('subscription.php?renewed=1');
    } elseif ($payMode === 'samad_credit') {
        if (($_POST['consent'] ?? '') !== '1') {
            $toastMsg = 'برای ادامه باید کسر مبلغ از اعتبار سماد را تأیید کنید.';
            $toastType = 'error';
        } else {
            ignore_user_abort(true);
            set_time_limit(120);
            session_write_close();
            $pay = pay_with_samad_credit($u);
            if ($pay['status'] === 'paid') redirect('subscription.php?renewed=1');
            $toastMsg = $pay['message'];
            $toastType = 'error';
        }
    } else {
        // TODO
        $toastMsg = 'درگاه پرداخت آنلاین در حال راه‌اندازی است.';
        $toastType = 'error';
    }
}
if (isset($_GET['renewed'])) {
    $toastMsg = 'اشتراک شما با موفقیت فعال و تمدید شد.';
    $toastType = 'success';
}
$u = current_user();
$active = sub_active($u);
$daysLeft = sub_days_left($u);

page_top('اشتراک', $u);
?>

<?php if ($toastMsg): ?>
  <div data-toast-msg="<?= esc($toastMsg) ?>" data-toast-type="<?= esc($toastType) ?>"></div>
<?php endif; ?>

<div class="sub-grid">
  <!-- Right Column | Account Status -->
  <div class="glass-card card-accent-top" style="display:flex;flex-direction:column;justify-content:space-between">
    <div>
      <div class="card-header">
        <div class="card-title">
          <div class="card-title-icon"><i class="fa-solid fa-id-card-clip"></i></div>
          <div>
            <h2>وضعیت اشتراک فعلی</h2>
            <p>جزئیات اعتبار زمانی حساب کاربری شما</p>
          </div>
        </div>
        <span class="status-pill <?= $active ? 'done' : 'auth_failed' ?>">
          <?= $active ? 'اشتراک فعال' : 'منقضی شده' ?>
        </span>
      </div>

      <div class="reservation-window" style="margin-bottom:20px">
        <div class="res-row">
          <span style="color:var(--text-secondary)">شماره دانشجویی متصل:</span>
          <strong><?= esc($u['student_number']) ?></strong>
        </div>
        <div class="res-row">
          <span style="color:var(--text-secondary)">تاریخ دقیق انقضا:</span>
          <strong dir="ltr"><?= esc(date('Y-m-d H:i', sub_expires_at($u))) ?></strong>
        </div>
        <div class="res-row <?= $active ? 'res-new' : 'res-warn' ?>">
          <span style="color:var(--text-secondary)">اعتبار باقی‌مانده:</span>
          <strong><?= $daysLeft ?> روز</strong>
        </div>
      </div>

      <div style="background:rgba(255,255,255,0.03);border:1px solid var(--border-subtle);border-radius:14px;padding:16px">
        <div style="font-weight:700;margin-bottom:6px;display:flex;align-items:center;gap:8px;color:#818cf8">
          <i class="fa-solid fa-circle-info"></i> راهنمای تمدید زودهنگام
        </div>
        <p style="font-size:0.88rem;color:var(--text-secondary)">
          در صورتی که هنوز از اعتبار فعلی شما باقی مانده باشد، با تمدید اشتراک، ۳۰ روز جدید دقیقاً به انتهای تاریخ انقضای فعلی اضافه می‌شود و هیچ روزی از اعتبار قبلی شما نمی‌سوزد.
        </p>
      </div>
    </div>
  </div>

  <!-- Left Column | Payment -->
  <div class="glass-card plan-highlight-card card-accent-top">
    <div class="card-header">
      <div class="card-title">
        <div class="card-title-icon" style="background:var(--grad-primary);color:#fff">
          <i class="fa-solid fa-crown"></i>
        </div>
        <div>
          <h2>پکیج کامل رزرو خودکار غذا</h2>
          <p>رزرو تمام وعده‌های هفته بدون نیاز به مراجعه دستی به سماد</p>
        </div>
      </div>
    </div>

    <p style="color:var(--text-secondary);font-size:0.93rem">
      با فعال‌سازی این سرویس، سرورهای ما به صورت ۲۴ ساعته زمان انتشار برنامه غذایی جدید در سامانه سماد را پایش و بلافاصله پس از باز شدن سلف، غذاهای هفته آینده را دقیقاً مطابق لیست اولویت‌بندی شما رزرو می‌کنند.
    </p>

    <div class="price-banner">
      <div>
        <span style="font-size:0.85rem;color:var(--text-secondary);display:block">مدت اعتبار بسته</span>
        <strong style="font-size:1.3rem">۳۰ روز کامل (یک ماه)</strong>
      </div>
      <div style="text-align:left">
        <?php if ($payMode === 'free'): ?>
          <span class="res-badge reserved-now" style="font-size:0.9rem">فعلاً رایگان (طرح تست)</span>
        <?php elseif ($payMode === 'samad_credit'): ?>
          <strong style="font-size:1.3rem;color:#34d399"><?= esc(number_format($priceTmn)) ?> تومان</strong>
          <span style="font-size:0.8rem;color:var(--text-secondary);display:block">از اعتبار سماد</span>
        <?php else: ?>
          <strong style="font-size:1.3rem;color:#34d399">پرداخت آنلاین</strong>
        <?php endif; ?>
      </div>
    </div>

    <ul class="checklist">
      <li><i class="fa-solid fa-check"></i> پایش خودکار و لحظه‌ای سامانه سماد برای انتشار برنامه هفته بعد</li>
      <li><i class="fa-solid fa-check"></i> انتخاب هوشمند غذا بر اساس جدول اولویت‌بندی شخصی شما</li>
      <li><i class="fa-solid fa-check"></i> امکان اجرای دستی و مشاهده گزارش وضعیت تک‌تک روزهای هفته</li>
      <li><i class="fa-solid fa-check"></i> پرداخت خودکار و تمدید اشتراک بلافاصله پس از انتقال وجه</li>
    </ul>

    <form method="post" data-loading>
      <?= csrf_field() ?>
      <?php if ($payMode === 'samad_credit'): ?>
        <div class="consent-box">
          <label class="consent-label">
            <input type="checkbox" name="consent" value="1" required>
            <span>تأیید می‌کنم که مبلغ <strong style="color:#fff"><?= esc(number_format($priceTmn)) ?> تومان</strong> از اعتبار سماد من بابت اشتراک کسر شود.</span>
          </label>
        </div>
      <?php endif; ?>
      <button type="submit" class="btn-gradient btn-emerald">
        <i class="fa-solid fa-credit-card"></i>
        <?php if ($payMode === 'free'): ?>فعالسازی رایگان
        <?php elseif ($payMode === 'samad_credit'): ?>پرداخت از اعتبار سماد
        <?php else: ?>پرداخت آنلاین<?php endif; ?>
      </button>
    </form>
  </div>
</div>

<?php page_bottom(); ?>