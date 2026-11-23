<?php
// cPanel Cron Jobs: Run per minute
// * * * * * /usr/local/bin/php /home/USER/foodapp/cron.php >/dev/null 2>&1
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/bootstrap.php';
set_time_limit(0);
$debug_mode    = (bool)cfg('debug_mode');
if ($debug_mode == true) {
    job_state_set('cron_heartbeat', date('c'));
}

$dow    = (int)date('N');   // 0 = Sunday | 6 = Saturday
$minute = (int)date('i');
$target = next_saturday_ymd();

if (job_state_get('enqueued_week') !== $target) {
    // Every 10 mins on Mondays, 2 mins on Tuesdays, 1 min on Wednesday
    $shouldProbe = ($dow === 1 && $minute % 10 === 0) || ($dow === 2 && $minute % 2 === 0) || $dow === 3;
    if ($shouldProbe) {
        $r = probe_week($target);
        if ($r === 'found') {
            $n = enqueue_week($target);
            job_state_set('enqueued_week', $target);
            app_log("menu found for $target; queued $n users");
        }
    }
}

$week = job_state_get('enqueued_week');
if ($week !== null && $week >= date('Y-m-d')) {
    process_pending($week, 50);
}