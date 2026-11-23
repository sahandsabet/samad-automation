<?php
declare(strict_types=1);
/*
 * Subscription payment via Samad credit transfer (PUT /rest/credit-transfers)
 * The amount and destination account are sourced exclusively from config.php; never from user input.
 *
 * Output of pay_with_samad_credit():
 *   ['status' => 'paid'|'failed'|'unknown', 'message' => string]
 *   paid    = Funds transferred and subscription registered.
 *   failed  = Confirmed that no funds were deducted.
 *   unknown = Funds may have been deducted (network outage / server error / subscription registration failure) -> Log + temporary block.
 */

class CreditNetError extends Exception { public $sent = true; }   // $sent=false means the request never reached Samad

function credit_put(string $token, string $to, int $amountRial): array {
    $body = json_encode(['username' => $to, 'creditTransferAmount' => $amountRial, 'nurtureProfileId' => null]);
    $ch = curl_init(DINING_BASE . '/rest/credit-transfers');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'PUT',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Accept: application/json, text/plain, */*',
            'User-Agent: Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36',
            'Expect:',
        ],
    ]);
    $raw   = curl_exec($ch);
    $errno = curl_errno($ch);
    $err   = curl_error($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) {
        $e = new CreditNetError($err);
        $e->sent = !in_array($errno, [6, 7, 35, 60], true);   // DNS / connect / SSL handshake: Nothing sent
        throw $e;
    }
    $json = json_decode((string)$raw, true);
    return [$code, is_array($json) ? $json : null, (string)$raw];
}

function pay_result(string $status, string $message): array { return ['status' => $status, 'message' => $message]; }

function pay_with_samad_credit(array $u): array {
    global $CFG;
    $to     = (string)($CFG['credit_transfer_to'] ?? '');
    $amount = (int)($CFG['price_rial'] ?? 0);
    $uid    = (int)$u['id'];

    if ($to === '' || $amount <= 0) return pay_result('failed', 'پیکربندی پرداخت کامل نیست.');
    if ((string)$u['student_number'] === $to) return pay_result('failed', 'این حساب همان حساب دریافت‌کننده است و نمی‌تواند به خودش انتقال بدهد.');
    if (rate_blocked('pay-unknown:' . $uid, 1, 900)) {
        return pay_result('failed', 'نتیجه‌ی پرداخت قبلی شما هنوز مشخص نیست. اول اعتبار سماد خود را بررسی کنید و ۱۵ دقیقه بعد دوباره تلاش کنید.');
    }
    if (rate_blocked('pay:' . $uid, 5, 3600)) return pay_result('failed', 'تعداد تلاش‌ها زیاد است. کمی بعد دوباره امتحان کنید.');

    // Atomic Lock: Prevents a user from making two simultaneous payments.
    $lockName = 'foodpay_' . $uid;
    $st = db()->prepare('SELECT GET_LOCK(?, 0)');
    $st->execute([$lockName]);
    $got = (int)$st->fetchColumn();
    $st->closeCursor();
    if ($got !== 1) return pay_result('failed', 'یک پرداخت دیگر از همین حساب در حال انجام است.');

    try {
        rate_hit('pay:' . $uid);
        $ref = 'sc' . base_convert((string)time(), 10, 36) . bin2hex(random_bytes(3));
        app_log("pay start uid=$uid ref=$ref amount=$amount to=$to");

        // Get Token
        try {
            $token = user_token($u);
        } catch (DiningAuthError $e) {
            return pay_result('failed', 'رمز سماد ذخیره‌شده‌ی شما معتبر نیست. اول از بخش تنظیمات رمز سماد را به‌روز کنید. (پولی کسر نشد)');
        } catch (DiningNetError $e) {
            return pay_result('failed', 'اتصال به سماد برقرار نشد. کمی بعد دوباره تلاش کنید. (پولی کسر نشد)');
        }

        // Retry (only once after a 401, using a fresh token; 401 indicates the request was not processed)
        $resp = null;
        for ($try = 0; $try < 2; $try++) {
            try {
                $resp = credit_put($token, $to, $amount);
            } catch (CreditNetError $e) {
                if (!$e->sent) return pay_result('failed', 'اتصال به سماد برقرار نشد. کمی بعد دوباره تلاش کنید. (پولی کسر نشد)');
                app_log("pay UNKNOWN uid=$uid ref=$ref net: " . $e->getMessage());
                rate_hit('pay-unknown:' . $uid);
                return pay_result('unknown', "ارتباط با سماد حین پرداخت قطع شد و نتیجه مشخص نیست. اعتبار سماد خود را بررسی کنید؛ اگر کسر شده بود با پشتیبانی تماس بگیرید. کد پیگیری: $ref");
            }
            if ($resp[0] === 401 && $try === 0) {
                try { $token = user_token($u, true); }
                catch (Throwable $e) { return pay_result('failed', 'ورود مجدد به سماد ناموفق بود. (پولی کسر نشد)'); }
                continue;
            }
            break;
        }
        [$code, $j, $raw] = $resp;

        // Checking result
        $isErr = is_array($j) && (($j['type'] ?? '') === 'ERROR');
        $p     = is_array($j) ? ($j['payload'] ?? []) : [];
        $okResp = $code >= 200 && $code < 300 && !$isErr && is_array($j)
            && ((int)($j['code'] ?? 0) === 10120000 || ($j['messageResource'] ?? '') === 'CREDIT_TRANSFER_SUCCESSFULLY_DONE')
            && (int)($p['creditTransferAmount'] ?? -1) === $amount
            && (string)($p['user']['username'] ?? '') === $to;

        if (!$okResp) {
            $insufficient = $code === 400 && ((int)($j['code'] ?? 0) === 10120009
                || ($j['messageResource'] ?? '') === 'CREDIT_TRANSFER_AMOUNT_GREATER_THAN_MAX_VIOLATION');
            if ($insufficient) {
                app_log("pay fail uid=$uid ref=$ref insufficient");
                return pay_result('failed', 'اعتبار سماد شما برای پرداخت این مبلغ کافی نیست. (پولی کسر نشد)');
            }
            if ($isErr && $code >= 400 && $code < 500) {
                app_log("pay fail uid=$uid ref=$ref http=$code code=" . (int)($j['code'] ?? 0));
                return pay_result('failed', 'سماد درخواست را رد کرد: ' . (string)($j['messageFa'] ?? "HTTP $code") . ' (پولی کسر نشد)');
            }
            // 5xx or unexpected 2xx response: The money might have gone through.
            app_log("pay UNKNOWN uid=$uid ref=$ref http=$code raw=" . substr($raw, 0, 300));
            rate_hit('pay-unknown:' . $uid);
            return pay_result('unknown', "پاسخ سماد قابل‌تأیید نبود و نتیجه مشخص نیست. اعتبار سماد خود را بررسی کنید؛ اگر کسر شده بود با پشتیبانی تماس بگیرید. کد پیگیری: $ref");
        }

        // Money transferred: Register the subscription (up to 3 times)
        app_log("pay transferred uid=$uid ref=$ref wage=" . (int)($p['creditTransferWage'] ?? 0));
        $done = false;
        for ($i = 0; $i < 3 && !$done; $i++) {
            try {
                renew_subscription($uid, 'samad', intdiv($amount, 10), $ref);   // The `amount` column in the `payments` table is in Tomans.
                $done = true;
            } catch (Throwable $e) {
                app_log("pay renew retry uid=$uid ref=$ref: " . $e->getMessage());
                usleep(300000);
            }
        }
        if (!$done) {
            app_log("pay CRITICAL uid=$uid ref=$ref amount=$amount: money transferred but subscription NOT renewed");
            rate_hit('pay-unknown:' . $uid);
            return pay_result('unknown', "پرداخت انجام شد ولی ثبت اشتراک با خطا مواجه شد. دوباره پرداخت نکنید و این کد پیگیری را به پشتیبانی بدهید: $ref");
        }
        app_log("pay ok uid=$uid ref=$ref");
        return pay_result('paid', 'پرداخت انجام شد و اشتراک شما تمدید شد.');
    } finally {
        $r = db()->prepare('SELECT RELEASE_LOCK(?)');
        $r->execute([$lockName]);
        $r->closeCursor();
    }
}