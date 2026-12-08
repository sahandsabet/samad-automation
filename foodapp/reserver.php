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
 * One-shot pizza switch per self and week.
 *
 * Before pizza is visible, one opted-in user is randomly selected for each self
 * to inspect the shared menu. Once pizza is visible, every eligible user of that
 * self is processed once, then that self is marked done until the next week.
 * Uses job_state only; no per-user/per-day watch table is required.
 */
function process_pizza_auto_watch(string $weekStart): int {
    // Never compete with the primary reservation queue.
    $q = db()->prepare("SELECT COUNT(*) FROM reserve_jobs WHERE week_start = ? AND status IN ('pending','running')");
    $q->execute([$weekStart]);
    if ((int)$q->fetchColumn() !== 0) return 0;

    $q = db()->prepare('SELECT COUNT(*) FROM reserve_jobs WHERE week_start = ?');
    $q->execute([$weekStart]);
    if ((int)$q->fetchColumn() === 0) return 0;

    $actions = 0;
    foreach ([1, 2] as $selfId) {
        $stateKey = 'pizza_once_self_' . $selfId;
        // Keep one fixed row per self: its value is the week already claimed/processed.
        if (job_state_get($stateKey) === $weekStart) continue;

        $lockName = 'pizza_once_self_' . $selfId . '_' . str_replace('-', '', $weekStart);
        $lock = db()->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) continue;

        try {
            // Re-check after acquiring the lock.
            if (job_state_get($stateKey) === $weekStart) continue;

            $activeSince = utc_now(time() - cfg('sub_days') * 86400);
            $st = db()->prepare(
                "SELECT * FROM users
                 WHERE self_id = ? AND pizza_auto_enabled = 1 AND sub_start > ?
                 ORDER BY RAND() LIMIT 1"
            );
            $st->execute([$selfId, $activeSince]);
            $probeUser = $st->fetch();
            if (!$probeUser) {
                // No eligible users in this self: this week's watcher has nothing to do.
                job_state_set($stateKey, $weekStart);
                continue;
            }

            // One menu request for this self. Refresh token once only on HTTP 401.
            try {
                $probeToken = user_token($probeUser);
                try {
                    $menu = dining_programs($probeToken, $weekStart, $selfId);
                } catch (DiningTokenExpired $e) {
                    $probeToken = user_token($probeUser, true);
                    $menu = dining_programs($probeToken, $weekStart, $selfId);
                }
            } catch (DiningAuthError | DiningNetError | DiningTokenExpired $e) {
                app_log("pizza-once probe failed self=$selfId user=" . $probeUser['id'] . ': ' . $e->getMessage());
                // Probe errors are not a signal that pizza is open. Retry the menu check next cadence.
                continue;
            }

            if (($menu['status'] ?? '') !== 'ok') continue;

            $programsByDate = [];
            foreach (($menu['payload']['selfWeekPrograms'] ?? []) as $dayPrograms) {
                if (!is_array($dayPrograms)) continue;
                foreach ($dayPrograms as $program) {
                    $date = (string)($program['date'] ?? '');
                    if ($date !== '') $programsByDate[$date][] = $program;
                }
            }

            $pizzaByDate = [];
            foreach ($programsByDate as $date => $programs) {
                foreach ($programs as $program) {
                    $isPizza = ((int)($program['foodId'] ?? 0) === 54)
                        || food_key((string)($program['foodName'] ?? '')) === food_key('پیتزا');
                    if (!$isPizza || (int)($program['mealTypeId'] ?? 0) !== 2) continue;
                    if (!empty($program['reserveRuleViolated']) || !empty($program['hideInPanel'])) continue;
                    $pizzaByDate[$date] = $program;
                    break;
                }
            }
            if (!$pizzaByDate) continue; // Still watching; next Cron cadence checks again.

            // Claim the self/week before fanning out, so another cron cannot start a second batch.
            job_state_set($stateKey, $weekStart);

            $usersSt = db()->prepare(
                "SELECT * FROM users
                 WHERE self_id = ? AND pizza_auto_enabled = 1 AND sub_start > ?
                 ORDER BY id"
            );
            $usersSt->execute([$selfId, $activeSince]);
            $users = $usersSt->fetchAll();

            foreach ($users as $u) {
                $uid = (int)$u['id'];
                try {
                    $token = user_token($u);
                    try {
                        $personal = dining_programs($token, $weekStart, $selfId);
                    } catch (DiningTokenExpired $e) {
                        $token = user_token($u, true);
                        $personal = dining_programs($token, $weekStart, $selfId);
                    }
                    if (($personal['status'] ?? '') !== 'ok') {
                        app_log("pizza-once user=$uid self=$selfId skipped: personal program unavailable");
                        continue;
                    }

                    $personalPayload = $personal['payload'];
                    $personalPrograms = [];
                    foreach (($personalPayload['selfWeekPrograms'] ?? []) as $dayPrograms) {
                        if (!is_array($dayPrograms)) continue;
                        foreach ($dayPrograms as $program) {
                            $date = (string)($program['date'] ?? '');
                            if ($date !== '') $personalPrograms[$date][] = $program;
                        }
                    }

                    $reservesByDate = [];
                    foreach (($personalPayload['userWeekReserves'] ?? []) as $reserve) {
                        if (empty($reserve['selected'])) continue;
                        if ((int)($reserve['mealTypeId'] ?? 0) !== 2) continue;
                        $date = (string)($reserve['programDate'] ?? '');
                        if ($date !== '') $reservesByDate[$date][] = $reserve;
                    }

                    foreach ($pizzaByDate as $date => $pizzaProgram) {
                        if ($date < date('Y-m-d')) continue;
                        $existing = $reservesByDate[$date] ?? [];
                        $alreadyPizza = false;
                        foreach ($existing as $r) {
                            if ((int)($r['foodId'] ?? 0) === 54
                                || food_key((string)($r['foodNames'] ?? $r['foodName'] ?? '')) === food_key('پیتزا')) {
                                $alreadyPizza = true;
                                break;
                            }
                        }
                        if ($alreadyPizza) {
                            app_log("pizza-once user=$uid date=$date already has pizza");
                            continue;
                        }

                        $oldReserve = $existing[0] ?? null;
                        if (!$oldReserve || (int)($oldReserve['id'] ?? 0) <= 0) {
                            app_log("pizza-once user=$uid date=$date skipped: no selected lunch reserve");
                            continue;
                        }

                        // Find the original meal's program so it can be restored if pizza PUT fails.
                        $oldProgram = null;
                        $oldFoodId = (int)($oldReserve['foodId'] ?? 0);
                        $oldFoodName = (string)($oldReserve['foodNames'] ?? $oldReserve['foodName'] ?? '');
                        foreach (($personalPrograms[$date] ?? []) as $candidate) {
                            if ((int)($candidate['mealTypeId'] ?? 0) !== 2) continue;
                            if ($oldFoodId > 0 && (int)($candidate['foodId'] ?? 0) !== $oldFoodId) continue;
                            if ($oldFoodId <= 0 && $oldFoodName !== ''
                                && food_key((string)($candidate['foodName'] ?? '')) !== food_key($oldFoodName)) continue;
                            if (!empty($candidate['reserveRuleViolated']) || !empty($candidate['hideInPanel'])) continue;
                            $oldProgram = $candidate;
                            break;
                        }

                        $reserveId = (int)$oldReserve['id'];
                        try {
                            [$deleted, $deleteMsg] = dining_delete_reserve($token, $reserveId);
                        } catch (DiningTokenExpired $e) {
                            $token = user_token($u, true);
                            [$deleted, $deleteMsg] = dining_delete_reserve($token, $reserveId);
                        }
                        if (!$deleted) {
                            app_log("pizza-once user=$uid date=$date delete failed: $deleteMsg");
                            continue; // Old meal is presumed intact; no retry this week.
                        }

                        $reserved = false;
                        $reserveMsg = '';
                        try {
                            try {
                                [$reserved, $reserveMsg] = dining_reserve(
                                    $token,
                                    (int)$pizzaProgram['programId'],
                                    (int)$pizzaProgram['foodTypeId'],
                                    (int)$pizzaProgram['mealTypeId']
                                );
                            } catch (DiningTokenExpired $e) {
                                $token = user_token($u, true);
                                [$reserved, $reserveMsg] = dining_reserve(
                                    $token,
                                    (int)$pizzaProgram['programId'],
                                    (int)$pizzaProgram['foodTypeId'],
                                    (int)$pizzaProgram['mealTypeId']
                                );
                            }
                        } catch (Throwable $e) {
                            // A failure after DELETE must enter rollback, including network/auth errors.
                            $reserveMsg = $e->getMessage();
                            $reserved = false;
                        }

                        if ($reserved) {
                            $actions++;
                            app_log("pizza-once success user=$uid self=$selfId date=$date");
                            continue;
                        }

                        // Pizza failed after DELETE: best-effort rollback to the original meal.
                        if ($oldProgram) {
                            $restored = false;
                            $restoreMsg = '';
                            try {
                                try {
                                    [$restored, $restoreMsg] = dining_reserve(
                                        $token,
                                        (int)$oldProgram['programId'],
                                        (int)$oldProgram['foodTypeId'],
                                        (int)$oldProgram['mealTypeId']
                                    );
                                } catch (DiningTokenExpired $e) {
                                    $token = user_token($u, true);
                                    [$restored, $restoreMsg] = dining_reserve(
                                        $token,
                                        (int)$oldProgram['programId'],
                                        (int)$oldProgram['foodTypeId'],
                                        (int)$oldProgram['mealTypeId']
                                    );
                                }
                            } catch (Throwable $e) {
                                $restoreMsg = $e->getMessage();
                                $restored = false;
                            }
                            app_log("pizza-once user=$uid date=$date pizza failed: $reserveMsg; rollback=" . ($restored ? 'ok' : 'failed: ' . $restoreMsg));
                        } else {
                            app_log("pizza-once user=$uid date=$date pizza failed: $reserveMsg; rollback unavailable (old program not found)");
                        }
                        // Do not retry this user/date on later cron ticks.
                    }
                } catch (DiningAuthError | DiningNetError | DiningTokenExpired $e) {
                    app_log("pizza-once user=$uid self=$selfId skipped: " . $e->getMessage());
                    continue;
                } catch (Throwable $e) {
                    app_log("pizza-once user=$uid self=$selfId unexpected error: " . $e->getMessage());
                    continue;
                }
            }

            // The self is now asleep for the remainder of this week, regardless of per-user outcomes.
            job_state_set($stateKey, $weekStart);
            app_log("pizza-once completed self=$selfId week=$weekStart users=" . count($users));
        } finally {
            $release = db()->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }
    return $actions;
}
