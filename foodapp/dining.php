<?php
declare(strict_types=1);

const DINING_BASE  = 'https://dining.sbu.ac.ir';
const DINING_BASIC = 'Basic c2FtYWQtbW9iaWxlOnNhbWFkLW1vYmlsZS1zZWNyZXQ=';
const DINING_SELF  = 1;

class DiningAuthError extends Exception {} // Wrong Creditionals
class DiningNetError  extends Exception {}
class DiningTokenExpired extends Exception {}

function dining_uuid(): string {
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

/** @return array [httpCode, jsonOrNull, rawBody] */
function dining_http(string $method, string $url, array $headers = [], ?string $body = null, string $step = ''): array {
    $headers[] = 'Accept: application/json, text/plain, */*';
    $headers[] = 'User-Agent: Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36';
    $headers[] = 'Expect:';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) throw new DiningNetError("[$step] $err");
    $json = json_decode($raw, true);
    return [$code, is_array($json) ? $json : null, $raw];
}

/** Login returns a token | throws DiningAuthError or DiningNetError. */
function dining_login(string $username, string $password): string {
    $nonce = dining_uuid();
    $variants = [
        ['application/x-www-form-urlencoded; charset=UTF-8', json_encode(['nonce' => $nonce])],
        ['application/json; charset=UTF-8',                  json_encode(['nonce' => $nonce])],
        ['application/x-www-form-urlencoded; charset=UTF-8', http_build_query(['nonce' => $nonce])],
    ];
    $validation = null;
    $last = '';
    foreach ($variants as [$ct, $body]) {
        try {
            [, $cap] = dining_http('POST', DINING_BASE . '/rest/captcha', ['Content-Type: ' . $ct], $body, 'captcha');
            $validation = $cap['payload']['validation'] ?? null;
            if ($validation) break;
            $last = 'no validation';
        } catch (DiningNetError $e) {
            $last = $e->getMessage();
        }
    }
    if (!$validation) throw new DiningNetError('captcha failed: ' . $last);

    [$code, $tok] = dining_http('POST', DINING_BASE . '/oauth/token', [
        'Authorization: ' . DINING_BASIC,
        'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
    ], http_build_query([
        'username'    => $username,
        'password'    => $password,
        'captchaText' => '',
        'validation'  => $validation,
        'nonce'       => $nonce,
        'grant_type'  => 'password',
        'scope'       => 'read write',
    ]), 'token');

    if (!empty($tok['access_token'])) return (string)$tok['access_token'];
    if ($tok === null || $code >= 500) throw new DiningNetError("token HTTP $code");
    throw new DiningAuthError((string)($tok['error_description'] ?? $tok['messageFa'] ?? 'نام کاربری یا رمز اشتباه است.'));
}

/**
 * Retrieves the first name and last name, and determines the gender ID (1 for male, 2 for female).
 * Executed only once during registration.
 */
function dining_fetch_profile(string $token): array {
    $ch = curl_init('https://dining.sbu.ac.ir/rest/users/me');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'GET',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ]);

    $body = curl_exec($ch);
    $errNo = curl_errno($ch);
    $errMsg = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errNo !== 0 || $body === false) {
        throw new DiningNetError('خطای شبکه در دریافت اطلاعات کاربری سماد: ' . $errMsg);
    }
    if ($code !== 200) {
        throw new DiningAuthError('خطا در دریافت پروفایل سماد (کد ' . $code . ')');
    }

    $json = json_decode($body, true);
    $payload = $json['payload'] ?? null;
    if (!is_array($payload)) {
        throw new DiningNetError('پاسخ نامعتبر از سرویس پروفایل سماد');
    }

    $firstName = trim((string)($payload['firstName'] ?? $payload['student']['firstName'] ?? ''));
    $lastName  = trim((string)($payload['lastName'] ?? $payload['student']['lastName'] ?? ''));
    $gender    = trim((string)($payload['gender'] ?? $payload['student']['gender'] ?? ''));

    // Gender identification: Female -> 2, Male -> 1
    $selfId = ($gender === 'زن') ? 2 : 1;

    return [
        'first_name' => $firstName,
        'last_name'  => $lastName,
        'self_id'    => $selfId,
    ];
}

/** @return array ['status'=>'ok','payload'=>..] | ['status'=>'none'] | ['status'=>'error','message'=>..] */
function dining_programs(string $token, string $weekStartYmd, int $selfId): array {
    global $CFG;
    $url = DINING_BASE . '/rest/reservations/programs/v2?' . http_build_query([
        'selfId'        => $selfId,
        'weekStartDate' => $weekStartYmd . ' 00:00:00',
    ], '', '&', PHP_QUERY_RFC3986);
    [$code, $json] = dining_http('GET', $url, ['Authorization: Bearer ' . $token], null, 'programs');
    if ($code === 401) throw new DiningTokenExpired();
    if ($json === null) throw new DiningNetError("programs HTTP $code");

    if ((int)($json['code'] ?? 0) === 10108005 || ($json['messageResource'] ?? '') === 'SELF_HAS_NO_PROGRAM') {
        return ['status' => 'none'];
    }
    
    $days = $json['payload']['selfWeekPrograms'] ?? null;
    if (!is_array($days) || count($days) === 0) {
        return ['status' => 'none'];
    }

    // Active days (at least 4 days)
    $activeDaysCount = 0;
    foreach ($days as $dayPrograms) {
        if (is_array($dayPrograms) && count($dayPrograms) > 0) {
            $activeDaysCount++;
        }
    }
    if ($activeDaysCount >= (int)($CFG['active_days'] ?? 4)) {
        return ['status' => 'ok', 'payload' => $json['payload']];
    }

    return ['status' => 'none'];
}

/** @return array [bool ok, string message] */
function dining_reserve(string $token, int $programId, int $foodTypeId, int $mealTypeId): array {
    $body = json_encode([
        'foodTypeId'       => $foodTypeId,
        'mealTypeId'       => $mealTypeId,
        'selectedCount'    => 1,
        'freeFoodSelected' => false,
        'selected'         => true,
    ]);
    [$code, $json] = dining_http('PUT', DINING_BASE . "/rest/reserves/$programId/reserve",
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json'], $body, 'reserve');
    if ($code === 401) throw new DiningTokenExpired();
    $isErr = is_array($json) && (($json['type'] ?? '') === 'ERROR');
    $ok = $code >= 200 && $code < 300 && !$isErr;
    return [$ok, (string)($json['messageFa'] ?? "HTTP $code")];
}

/** Deletes an existing reservation by its reserve ID. */
function dining_delete_reserve(string $token, int $reserveId): array {
    [$code, $json] = dining_http('DELETE', DINING_BASE . "/rest/reserves/$reserveId",
        ['Authorization: Bearer ' . $token], null, 'delete-reserve');
    if ($code === 401) throw new DiningTokenExpired();
    $isErr = is_array($json) && (($json['type'] ?? '') === 'ERROR');
    $ok = $code >= 200 && $code < 300 && !$isErr;
    return [$ok, (string)($json['messageFa'] ?? $json['message'] ?? "HTTP $code")];
}

/** Normalizing food names for matching: spaces, periods, parentheses, Arabic variants, and zero-width non-joiners are ignored */
function food_key(string $s): string {
    $s = strtr($s, ['ي' => 'ی', 'ك' => 'ک', 'ۀ' => 'ه', 'ة' => 'ه']);
    $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{200C}\x{200D}]/u', '', $s);
    return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $s));
}
