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

$dow    = (int)date('N');   // PHP N: Monday=1 ... Sunday=7
$minute = (int)date('i');
$target = next_saturday_ymd();
$shouldProbe = ($dow === 1 && $minute % 10 === 0)
            || ($dow === 2 && $minute % 2 === 0)
            || ($dow === 3);
$shouldPizzaWatch = $shouldProbe; // Same polling cadence as the primary menu probe

if (job_state_get('enqueued_week') !== $target) {
    // Every 10 mins on Mondays, 2 mins on Tuesdays, 1 min on Wednesday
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
    // Primary reservation queue always gets the first and exclusive opportunity to run.
    process_pending($week, 50);
    // Secondary pizza watcher starts only after every primary job is finished.
    // It follows the same Monday/Tuesday/Wednesday polling cadence as the main menu probe.
    if ($shouldPizzaWatch) {
        process_pizza_auto_watch($week);
    }
}
