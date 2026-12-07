<?php
declare(strict_types=1);

const FA_DAYS = [
    'Saturday' => 'شنبه', 'Sunday' => 'یکشنبه', 'Monday' => 'دوشنبه', 'Tuesday' => 'سه‌شنبه',
    'Wednesday' => 'چهارشنبه', 'Thursday' => 'پنجشنبه', 'Friday' => 'جمعه',
];

function next_saturday_ymd(): string {
    // If today is Saturday, then next week's Saturday
    return date('Y-m-d', strtotime('next saturday'));
}

function app_log(string $msg): void {
    @mkdir(__DIR__ . '/logs', 0750, true);
    @file_put_contents(__DIR__ . '/logs/app.log', date('Y-m-d H:i:s') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function job_state_get(string $k): ?string {
    $st = db()->prepare('SELECT v FROM job_state WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}
function job_state_set(string $k, string $v): void {
    $now = utc_now();
    db()->prepare('INSERT INTO job_state (k, v, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE v = ?, updated_at = ?')
        ->execute([$k, $v, $now, $v, $now]);
}

/**
 * Days allowed for user bookings: 0 (Saturday) through 4 (Wednesday).
 * The absence of a table or record implies the legacy default setting: all five days are active.
 * This fallback ensures that existing bookings are not interrupted prior to the execution of the migration.
 */
function user_reservation_days(int $uid): array {
    try {
        $st = db()->prepare('SELECT day_index FROM user_reservation_days WHERE user_id = ? ORDER BY day_index');
        $st->execute([$uid]);
        $days = array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
        $days = array_values(array_filter($days, static fn($d) => $d >= 0 && $d <= 4));
        sort($days);
        return $days ?: [0, 1, 2, 3, 4];
    } catch (PDOException $e) {
        // If the migration has not yet been executed, the old behavior (every five days) is maintained.
        if ($e->getCode() !== '42S02') {
            app_log('reservation days read fallback for user ' . $uid . ': ' . $e->getMessage());
        }
        return [0, 1, 2, 3, 4];
    } catch (Throwable $e) {
        app_log('reservation days read fallback for user ' . $uid . ': ' . $e->getMessage());
        return [0, 1, 2, 3, 4];
    }
}

/** Atomic reservation for selected days; at least one day must be active. */
function save_user_reservation_days(int $uid, array $days): bool {
    $normalized = [];
    foreach ($days as $day) {
        if (is_int($day)) {
            $value = $day;
        } elseif (is_string($day) && preg_match('/^[0-4]$/D', $day)) {
            $value = (int)$day;
        } else {
            return false;
        }
        if ($value < 0 || $value > 4) return false;
        $normalized[$value] = $value;
    }
    if (!$normalized) return false;
    sort($normalized);

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM user_reservation_days WHERE user_id = ?')->execute([$uid]);
        $ins = $pdo->prepare('INSERT INTO user_reservation_days (user_id, day_index, created_at) VALUES (?,?,?)');
        $now = utc_now();
        foreach ($normalized as $day) $ins->execute([$uid, $day, $now]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        app_log('reservation days save failed for user ' . $uid . ': ' . $e->getMessage());
        return false;
    }
}

/** Day number relative to Saturday (the start of the week); accepts only Saturday through Wednesday. */
function reservation_day_index(string $date, string $weekStart): ?int {
    $tz = new DateTimeZone('UTC');
    // The API may return the date in YYYY-MM-DD or ISO datetime format.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:$|[T ])/D', $date)) return null;
    $datePart = substr($date, 0, 10);
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $datePart, $tz);
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $weekStart, $tz);
    if (!$day || !$start || $day->format('Y-m-d') !== $datePart || $start->format('Y-m-d') !== $weekStart) {
        return null;
    }
    $diff = (int)(($day->getTimestamp() - $start->getTimestamp()) / 86400);
    return ($diff >= 0 && $diff <= 4) ? $diff : null;
}

function reload_user(int $id): ?array {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function save_run_result(int $uid, string $status, array $lines): void {
    $json = json_encode(['status' => $status, 'lines' => $lines], JSON_UNESCAPED_UNICODE);
    db()->prepare('UPDATE users SET last_run_at = ?, last_run_result = ? WHERE id = ?')
        ->execute([utc_now(), $json, $uid]);
}

/** Returns the stored (encrypted) token; if it doesn't exist or if 'force' is set, it performs a login and stores the token. */
function user_token(array $u, bool $force = false): string {
    if (!$force && !empty($u['dining_token_enc'])) {
        $t = dec_secret($u['dining_token_enc']);
        if ($t !== null && $t !== '') return $t;
    }
    $samad = dec_secret($u['samad_password_enc']);
    if ($samad === null) throw new DiningAuthError('رمز سماد قابل خواندن نیست.');
    $t = dining_login($u['student_number'], $samad);
    db()->prepare('UPDATE users SET dining_token_enc = ?, dining_token_at = ? WHERE id = ?')
        ->execute([enc_secret($t), utc_now(), $u['id']]);
    return $t;
}

/**
 * Reserving meals for the week starting at `weekStart` for a user, based on their preferences.
 * For each day/meal: If a reservation already exists, it is skipped; otherwise, starting from priority 1,
 * it reserves the first available meal that can be booked.
 * @throws DiningAuthError|DiningNetError
 */
function reserve_for_user(array $u, string $weekStart): array {
    $st = db()->prepare('SELECT food_id, priority FROM user_priorities WHERE user_id = ?');
    $st->execute([$u['id']]);
    $prio = $st->fetchAll(PDO::FETCH_KEY_PAIR);          // food_id => priority
    if (!$prio) return ['status' => 'skipped', 'lines' => ['اولویتی ثبت نشده.']];

    // The day settings apply equally to both automatic and manual execution.
    $selectedDays = array_fill_keys(user_reservation_days((int)$u['id']), true);

    $keyToFood = [];
    foreach (db()->query('SELECT id, name FROM foods') as $f) $keyToFood[food_key($f['name'])] = (int)$f['id'];

    $selfId = (int)($u['self_id'] ?? 1);
    if ($selfId !== 1 && $selfId !== 2) $selfId = 1;

    $token = user_token($u);
    try {
        $res = dining_programs($token, $weekStart, $selfId);
    } catch (DiningTokenExpired $e) {
        $token = user_token($u, true);
        $res = dining_programs($token, $weekStart, $selfId);
    }
    if ($res['status'] === 'none')  return ['status' => 'no_program', 'lines' => ['برنامه غذایی هفته آینده هنوز منتشر نشده.']];
    if ($res['status'] === 'error') throw new DiningNetError($res['message']);
    $payload = $res['payload'];

    $reserved = [];
    foreach ($payload['userWeekReserves'] ?? [] as $r) {
        if (!empty($r['selected'])) $reserved[$r['programDate'] . '|' . $r['mealTypeId']] = true;
    }

    $lines = [];
    $unknown = [];
    $failed = false;
    foreach ($payload['selfWeekPrograms'] as $day) {
        if (!$day) continue;
        $date  = (string)$day[0]['date'];
        $dayFa = FA_DAYS[$day[0]['dayTranslated'] ?? ''] ?? '';
        $dayIndex = reservation_day_index($date, $weekStart);
        if ($dayIndex === null) {
            $lines[] = "$date: خارج از بازه شنبه تا چهارشنبه است و بررسی نشد.";
            continue;
        }
        if (!isset($selectedDays[$dayIndex])) {
            $lines[] = "$dayFa $date: طبق روزهای انتخابی شما رزرو نمی‌شود.";
            continue;
        }
        $slots = [];
        foreach ($day as $p) $slots[$p['mealTypeId']][] = $p;

        foreach ($slots as $meal => $progs) {
            $label = trim("$dayFa $date " . ($progs[0]['mealTypeName'] ?? ''));
            if (isset($reserved["$date|$meal"])) { $lines[] = "$label: قبلا رزرو شده."; continue; }

            $cands = [];
            foreach ($progs as $p) {
                if (!empty($p['reserveRuleViolated']) || !empty($p['hideInPanel'])) continue;
                $fid = $keyToFood[food_key((string)$p['foodName'])] ?? null;
                if ($fid === null) { $unknown[] = (string)$p['foodName']; continue; }
                if (!isset($prio[$fid])) continue;
                $cands[] = [(int)$prio[$fid], $p];
            }
            usort($cands, fn($a, $b) => $a[0] <=> $b[0]);

            if (!$cands) { $lines[] = "$label: غذای قابل رزروی از لیست تو پیدا نشد."; continue; }

            $done = false;
            $lastMsg = '';
            foreach ($cands as [, $p]) {
                try {
                    [$ok, $msg] = dining_reserve($token, (int)$p['programId'], (int)$p['foodTypeId'], (int)$p['mealTypeId']);
                } catch (DiningTokenExpired $e) {
                    $token = user_token($u, true);
                    [$ok, $msg] = dining_reserve($token, (int)$p['programId'], (int)$p['foodTypeId'], (int)$p['mealTypeId']);
                }
                if ($ok) { $lines[] = "$label: «{$p['foodName']}» رزرو شد."; $done = true; break; }
                $lastMsg = $msg;
                usleep(300000);
            }
            if (!$done) { $lines[] = "$label: رزرو انجام نشد ($lastMsg)."; $failed = true; }
        }
    }
    return [
        'status'  => $failed ? 'partial' : 'done',
        'lines'   => $lines,
        'unknown' => array_values(array_unique($unknown)),
    ];
}

/** A secure version that converts errors into a result and saves the result for the user.*/
function run_user_job(array $u, string $weekStart): array {
    try {
        $r = reserve_for_user($u, $weekStart);
    } catch (DiningAuthError $e) {
        $r = ['status' => 'auth_failed',
              'lines'  => ['ورود به سماد ناموفق بود: ' . $e->getMessage() . ' (از منوی «رمز سماد» رمز رو به‌روزرسانی کن)']];
    } catch (DiningNetError | DiningTokenExpired $e) {
        app_log('user ' . $u['id'] . ' net error: ' . $e->getMessage());
        $r = ['status' => 'net_error', 'lines' => ['خطا در ارتباط با سماد. دوباره تلاش میشه یا دستی اجرا کن.']];
    }
    if (!empty($r['unknown'])) app_log('unknown foods: ' . implode(' | ', $r['unknown']));
    save_run_result((int)$u['id'], $r['status'], $r['lines']);
    return $r;
}

/* ======(Cron Side)====== */

/** Checks with a random user whether the schedule for next week has been released:'found' | 'none' | 'error' */
function probe_week(string $week): string {
    for ($i = 0; $i < 3; $i++) {
        $st = db()->prepare('SELECT * FROM users WHERE sub_start > ? ORDER BY RAND() LIMIT 1');
        $st->execute([utc_now(time() - cfg('sub_days') * 86400)]);
        $u = $st->fetch();
        if (!$u) return 'error';
        try {
            $selfId = (int)($u['self_id'] ?? 1);
            if ($selfId !== 1 && $selfId !== 2) $selfId = 1;
            $token = user_token($u);
            try {
                $r = dining_programs($token, $week, $selfId);
            } catch (DiningTokenExpired $e) {
                $token = user_token($u, true);
                $r = dining_programs($token, $week, $selfId);
            }
            if ($r['status'] === 'ok')   return 'found';
            if ($r['status'] === 'none') return 'none';
            app_log('probe error: ' . $r['message']);
            return 'error';
        } catch (DiningAuthError $e) {
            app_log('probe auth fail for user ' . $u['id']);
            continue;                       // Check with another user
        } catch (DiningNetError | DiningTokenExpired $e) {
            app_log('probe net error: ' . $e->getMessage());
            return 'error';
        }
    }
    return 'error';
}

function enqueue_week(string $week): int {
    $st = db()->prepare(
        "INSERT IGNORE INTO reserve_jobs (week_start, user_id, status, updated_at)
         SELECT ?, id, 'pending', ? FROM users WHERE sub_start > ?"
    );
    $st->execute([$week, utc_now(), utc_now(time() - cfg('sub_days') * 86400)]);
    return $st->rowCount();
}

/** Processes the queue for up to `budgetSec` seconds. Running multiple concurrent cron jobs is also safe (thanks to atomic claiming). */
function process_pending(string $week, int $budgetSec): int {
    $runStartedAt = utc_now();
    $deadline = time() + $budgetSec;
    $count = 0;

    db()->prepare("UPDATE reserve_jobs SET status = 'pending' WHERE status = 'running' AND claimed_at < ?")
        ->execute([utc_now(time() - 600)]);

    while (time() < $deadline) {
        $claim = bin2hex(random_bytes(8));
        /** Important note: The condition `AND updated_at < $runStartedAt` ensures that users who were
          * already processed during the current cron tick—and marked as `no_program`—are not selected again, 
          * preventing the rest of the queue from being held up. */
        $st = db()->prepare(
            "UPDATE reserve_jobs SET status = 'running', claim = ?, claimed_at = ?, updated_at = ?
             WHERE week_start = ? AND status = 'pending' AND updated_at < ?
             ORDER BY id LIMIT 3"
        );
        $st->execute([$claim, utc_now(), utc_now(), $week, $runStartedAt]);
        if ($st->rowCount() === 0) break;

        $q = db()->prepare("SELECT * FROM reserve_jobs WHERE claim = ? AND status = 'running'");
        $q->execute([$claim]);
        foreach ($q->fetchAll() as $j) {
            if (time() >= $deadline) {
                db()->prepare("UPDATE reserve_jobs SET status = 'pending' WHERE id = ?")->execute([$j['id']]);
                continue;
            }
            $u = reload_user((int)$j['user_id']);
            if (!$u || !sub_active($u)) {
                db()->prepare("UPDATE reserve_jobs SET status = 'skipped', updated_at = ? WHERE id = ?")->execute([utc_now(), $j['id']]);
                continue;
            }

            $r = run_user_job($u, $week);
            $attempts = (int)$j['attempts'] + 1;

            if ($r['status'] === 'no_program') {
                // It waits up to 180 attempts (based on checks performed via cron jobs) for the self to open.
                $status = $attempts < 180 ? 'pending' : 'failed';
            } elseif ($r['status'] === 'net_error') {
                $status = $attempts < 10 ? 'pending' : 'failed';
            } elseif (in_array($r['status'], ['auth_failed', 'skipped'], true)) {
                $status = 'failed';
            } else {
                // 'Done' or 'partial' (e.g., due to insufficient stock or lack of priority) -> the case is closed.
                $status = 'done';
            }

            db()->prepare('UPDATE reserve_jobs SET status = ?, attempts = ?, result = ?, updated_at = ? WHERE id = ?')
                ->execute([$status, $attempts, $r['status'], utc_now(), $j['id']]);
            $count++;
            usleep(200000);
        }
    }
    return $count;
}

/* ======(Optional Pizza Auto-Switch)====== */

/**
 * Runs only after every job in the normal weekly queue has left pending/running.
 * It uses the same programs endpoint, token refresh flow and per-minute cron cadence
 * as the main reserver. Each date is tracked independently to make DELETE/PUT retries safe.
 */
function process_pizza_auto_watch(string $weekStart): int {
    // Do not start the secondary workflow while the primary queue is still running.
    $q = db()->prepare("SELECT COUNT(*) FROM reserve_jobs WHERE week_start = ? AND status IN ('pending','running')");
    $q->execute([$weekStart]);
    if ((int)$q->fetchColumn() !== 0) return 0;

    // A missing primary queue means this week was never enqueued; do not start a watcher.
    $q = db()->prepare('SELECT COUNT(*) FROM reserve_jobs WHERE week_start = ?');
    $q->execute([$weekStart]);
    if ((int)$q->fetchColumn() === 0) return 0;

    // Avoid two overlapping cron processes polling/cancelling for the same week.
    $lockName = 'pizza_auto_' . str_replace('-', '', $weekStart);
    $lock = db()->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) return 0;

    $actions = 0;
    try {
        $users = db()->query('SELECT * FROM users WHERE pizza_auto_enabled = 1')->fetchAll();
        $today = date('Y-m-d');

        foreach ($users as $u) {
            if (!sub_active($u)) continue;

            $uid = (int)$u['id'];
            // Create one independent state row for each valid reservation day (Saturday-Wednesday).
            for ($i = 0; $i <= 4; $i++) {
                $date = date('Y-m-d', strtotime($weekStart . " +$i days"));
                db()->prepare(
                    "INSERT IGNORE INTO pizza_auto_watch (user_id, week_start, program_date, status, updated_at)
                     VALUES (?, ?, ?, 'watching', ?)"
                )->execute([$uid, $weekStart, $date, utc_now()]);
            }

            $pendingDays = db()->prepare(
                "SELECT COUNT(*) FROM pizza_auto_watch
                 WHERE user_id = ? AND week_start = ? AND status <> 'done' AND program_date >= ?"
            );
            $pendingDays->execute([$uid, $weekStart, $today]);
            if ((int)$pendingDays->fetchColumn() === 0) continue;

            try {
                $selfId = (int)($u['self_id'] ?? 1);
                if ($selfId !== 1 && $selfId !== 2) $selfId = 1;
                $token = user_token($u);
                try {
                    $programResult = dining_programs($token, $weekStart, $selfId);
                } catch (DiningTokenExpired $e) {
                    $token = user_token($u, true);
                    $programResult = dining_programs($token, $weekStart, $selfId);
                }
                if (($programResult['status'] ?? '') !== 'ok') continue;

                $payload = $programResult['payload'];
                $programsByDate = [];
                foreach (($payload['selfWeekPrograms'] ?? []) as $dayPrograms) {
                    if (!is_array($dayPrograms) || !$dayPrograms) continue;
                    foreach ($dayPrograms as $program) {
                        $date = (string)($program['date'] ?? '');
                        if ($date !== '') $programsByDate[$date][] = $program;
                    }
                }

                $reservesByDate = [];
                foreach (($payload['userWeekReserves'] ?? []) as $reserve) {
                    if (empty($reserve['selected'])) continue;
                    if ((int)($reserve['mealTypeId'] ?? 0) !== 2) continue; // lunch only
                    $date = (string)($reserve['programDate'] ?? '');
                    if ($date !== '') $reservesByDate[$date][] = $reserve;
                }

                $st = db()->prepare(
                    "SELECT * FROM pizza_auto_watch
                     WHERE user_id = ? AND week_start = ? AND status <> 'done' AND program_date >= ?
                     ORDER BY program_date"
                );
                $st->execute([$uid, $weekStart, $today]);

                foreach ($st->fetchAll() as $watch) {
                    $date = (string)$watch['program_date'];
                    if ($date < $today) continue; // Never alter a past day's reservation.

                    $pizzaProgram = null;
                    foreach (($programsByDate[$date] ?? []) as $program) {
                        $isPizza = ((int)($program['foodId'] ?? 0) === 54)
                            || food_key((string)($program['foodName'] ?? '')) === food_key('پیتزا');
                        if (!$isPizza || (int)($program['mealTypeId'] ?? 0) !== 2) continue;
                        if (!empty($program['reserveRuleViolated']) || !empty($program['hideInPanel'])) continue;
                        $pizzaProgram = $program;
                        break;
                    }
                    if (!$pizzaProgram) continue; // Pizza is not open for this date yet.

                    $currentReserves = $reservesByDate[$date] ?? [];
                    $currentReserve = $currentReserves[0] ?? null;

                    // A previous PUT may have succeeded even if its response was lost.
                    // Detect an already-booked pizza before attempting another PUT.
                    $hasPizzaReserve = false;
                    foreach ($currentReserves as $existing) {
                        if (((int)($existing['foodId'] ?? 0) === 54)
                            || food_key((string)($existing['foodNames'] ?? '')) === food_key('پیتزا')) {
                            $hasPizzaReserve = true;
                            break;
                        }
                    }
                    if ($hasPizzaReserve) {
                        db()->prepare(
                            "UPDATE pizza_auto_watch SET status='done', updated_at=?, result='pizza_already_reserved' WHERE id=?"
                        )->execute([utc_now(), $watch['id']]);
                        continue;
                    }

                    // 'deleting' makes the DELETE operation recoverable if the HTTP response
                    // is lost: on the next tick, we inspect whether the old reserve still exists.
                    if ($watch['status'] === 'deleting') {
                        $deletingReserve = null;
                        foreach ($currentReserves as $existing) {
                            if ((int)($existing['id'] ?? 0) === (int)($watch['reserve_id'] ?? 0)) {
                                $deletingReserve = $existing;
                                break;
                            }
                        }
                        if ($deletingReserve) {
                            $reserveId = (int)$deletingReserve['id'];
                            try {
                                [$deleted, $deleteMessage] = dining_delete_reserve($token, $reserveId);
                            } catch (DiningTokenExpired $e) {
                                $token = user_token($u, true);
                                [$deleted, $deleteMessage] = dining_delete_reserve($token, $reserveId);
                            }
                            if (!$deleted) {
                                app_log("pizza-auto delete retry failed user=$uid date=$date reserve=$reserveId message=$deleteMessage");
                                continue;
                            }
                        }
                        // The exact old reserve is gone; don't touch any newer manual reservation.
                        db()->prepare(
                            "UPDATE pizza_auto_watch SET status='pending_reserve', updated_at=?, result='old_reservation_deleted' WHERE id=?"
                        )->execute([utc_now(), $watch['id']]);
                    } elseif ($watch['status'] !== 'pending_reserve') {
                        if (!$currentReserve) continue; // User has no selected lunch to replace.
                        $reserveId = (int)($currentReserve['id'] ?? 0);
                        if ($reserveId <= 0) continue;

                        // Persist intent before DELETE so a lost response can be reconciled next tick.
                        db()->prepare(
                            "UPDATE pizza_auto_watch SET status='deleting', reserve_id=?, updated_at=?, result='deleting_old_reservation' WHERE id=?"
                        )->execute([$reserveId, utc_now(), $watch['id']]);

                        try {
                            [$deleted, $deleteMessage] = dining_delete_reserve($token, $reserveId);
                        } catch (DiningTokenExpired $e) {
                            $token = user_token($u, true);
                            [$deleted, $deleteMessage] = dining_delete_reserve($token, $reserveId);
                        }
                        if (!$deleted) {
                            app_log("pizza-auto delete failed user=$uid date=$date reserve=$reserveId message=$deleteMessage");
                            continue;
                        }

                        db()->prepare(
                            "UPDATE pizza_auto_watch SET status='pending_reserve', updated_at=?, result='old_reservation_deleted' WHERE id=?"
                        )->execute([utc_now(), $watch['id']]);
                    }

                    try {
                        [$reserved, $reserveMessage] = dining_reserve(
                            $token,
                            (int)$pizzaProgram['programId'],
                            (int)$pizzaProgram['foodTypeId'],
                            (int)$pizzaProgram['mealTypeId']
                        );
                    } catch (DiningTokenExpired $e) {
                        $token = user_token($u, true);
                        [$reserved, $reserveMessage] = dining_reserve(
                            $token,
                            (int)$pizzaProgram['programId'],
                            (int)$pizzaProgram['foodTypeId'],
                            (int)$pizzaProgram['mealTypeId']
                        );
                    }

                    if ($reserved) {
                        db()->prepare(
                            "UPDATE pizza_auto_watch SET status='done', updated_at=?, result='pizza_reserved' WHERE id=?"
                        )->execute([utc_now(), $watch['id']]);
                        app_log("pizza-auto success user=$uid date=$date");
                        $actions++;
                    } else {
                        // Keep pending_reserve so the next cron tick retries without deleting anything else.
                        db()->prepare(
                            "UPDATE pizza_auto_watch SET updated_at=?, result=? WHERE id=?"
                        )->execute([utc_now(), 'pizza_reserve_failed: ' . $reserveMessage, $watch['id']]);
                        app_log("pizza-auto reserve failed user=$uid date=$date message=$reserveMessage");
                    }
                }
            } catch (DiningAuthError $e) {
                app_log("pizza-auto auth failed user=$uid: " . $e->getMessage());
            } catch (DiningNetError | DiningTokenExpired $e) {
                app_log("pizza-auto network error user=$uid: " . $e->getMessage());
            } catch (Throwable $e) {
                app_log("pizza-auto error user=$uid: " . $e->getMessage());
            }
        }
    } finally {
        $release = db()->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }

    return $actions;
}

