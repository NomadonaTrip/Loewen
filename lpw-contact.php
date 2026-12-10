<?php
/**
 * Contact form handler for loewenpropertyworks.ca
 *
 * Bots used to post straight to the public Formspree URL, skipping every
 * check on the page. Now the browser posts here, every check runs on the
 * server, and only messages that pass are forwarded to Formspree. The
 * Formspree URL lives only in the private config below, never in page
 * source or git, so bots have nothing to post to and the Formspree spam
 * folder stays empty.
 *
 *   1. POST only, from our own origin
 *   2. Honeypot empty (bots that fill it get a fake success)
 *   3. Not submitted faster than a human could type
 *   4. Cloudflare Turnstile token verified with Cloudflare
 *   5. Per-IP rate limit
 *   6. Field validation (lengths, email format, link-stuffing)
 *
 * Secrets live OUTSIDE the web root (next to public_html_static, not inside it):
 *   <home>/lpw-private/contact-config.php
 * It returns ['turnstile_secret' => '...', 'formspree_url' => '...'].
 */

declare(strict_types=1);

const ALLOWED_ORIGINS   = ['https://loewenpropertyworks.ca', 'https://www.loewenpropertyworks.ca'];
const ALLOWED_HOSTNAMES = ['loewenpropertyworks.ca', 'www.loewenpropertyworks.ca'];
const TURNSTILE_ACTION  = 'contact';
const MIN_FILL_SECONDS  = 3;
const RATE_LIMIT_MAX    = 10;   // submissions per IP...
const RATE_LIMIT_WINDOW = 3600; // ...per this many seconds
const MAX_LINKS         = 3;
const CONTACT_EMAIL     = 'robl@loewenpropertyworks.ca';
const CONTACT_PHONE     = '(519) 588-2264';

// Only these subjects may be requested by the page; anything else falls back
// to the default so the form can't be used to set arbitrary email subjects.
const SUBJECTS = [
    'windrow' => 'Windrow clearing booking',
];
const DEFAULT_SUBJECT = 'New message from loewenpropertyworks.ca';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, bool $ok, string $message = ''): void
{
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $message]);
    exit;
}

function field(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

$fallback = 'Sorry, something went wrong sending your message. Please call '
    . CONTACT_PHONE . ' or email ' . CONTACT_EMAIL . '.';

// ── 1. Method & origin ────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, false, 'Method not allowed.');
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && !in_array($origin, ALLOWED_ORIGINS, true)) {
    respond(403, false, 'Forbidden.');
}

// ── Config (outside web root) ─────────────────────────────────
$privateDir = dirname(__DIR__) . '/lpw-private';
$configPath = $privateDir . '/contact-config.php';
if (!is_readable($configPath)) {
    error_log('lpw-contact.php: config not found at ' . $configPath);
    respond(500, false, $fallback);
}
$config = require $configPath;
foreach (['turnstile_secret', 'formspree_url'] as $key) {
    if (empty($config[$key]) || !is_string($config[$key])) {
        error_log("lpw-contact.php: config missing '$key'");
        respond(500, false, $fallback);
    }
}

// ── 2. Honeypot: pretend success so bots don't adapt ──────────
if (field('_gotcha') !== '') {
    respond(200, true);
}

// ── 3. Too fast to be human ───────────────────────────────────
$startedMs = (int) field('ts');
if ($startedMs <= 0 || (microtime(true) * 1000 - $startedMs) < MIN_FILL_SECONDS * 1000) {
    respond(200, true);
}

// ── 4. Cloudflare Turnstile ───────────────────────────────────
$token = field('cf-turnstile-response');
if ($token === '' || strlen($token) > 2048) {
    respond(400, false, 'Please wait for the security check to finish, then try again.');
}

$verify = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
curl_setopt_array($verify, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query([
        'secret'   => $config['turnstile_secret'],
        'response' => $token,
        'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
    ]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 10,
]);
$verifyBody = curl_exec($verify);
curl_close($verify);

$result = is_string($verifyBody) ? json_decode($verifyBody, true) : null;
if (!is_array($result)) {
    error_log('lpw-contact.php: Turnstile verification request failed');
    respond(502, false, $fallback);
}
if (
    empty($result['success'])
    || !in_array($result['hostname'] ?? '', ALLOWED_HOSTNAMES, true)
    || ($result['action'] ?? '') !== TURNSTILE_ACTION
) {
    respond(400, false, 'Verification failed. Please refresh the page and try again.');
}

// ── 5. Rate limit per IP ──────────────────────────────────────
$rateDir = $privateDir . '/ratelimit';
if (!is_dir($rateDir)) {
    @mkdir($rateDir, 0700, true);
}
$ip       = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateFile = $rateDir . '/' . hash('sha256', $ip) . '.json';
$now      = time();
$handle   = @fopen($rateFile, 'c+');
if ($handle !== false) {
    flock($handle, LOCK_EX);
    $hits = json_decode((string) stream_get_contents($handle), true);
    $hits = array_values(array_filter(
        is_array($hits) ? $hits : [],
        fn($t) => is_int($t) && $t > $now - RATE_LIMIT_WINDOW
    ));
    if (count($hits) >= RATE_LIMIT_MAX) {
        flock($handle, LOCK_UN);
        fclose($handle);
        respond(429, false, 'Too many messages. Please try again later, or call '
            . CONTACT_PHONE . ' or email ' . CONTACT_EMAIL . '.');
    }
    $hits[] = $now;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($hits));
    flock($handle, LOCK_UN);
    fclose($handle);
}

// ── 6. Validate fields ────────────────────────────────────────
$name    = field('name');
$email   = field('email');
$message = field('message');

if ($name === '' || mb_strlen($name) > 100) {
    respond(422, false, 'Please enter your name.');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
    respond(422, false, 'Please enter a valid email address.');
}
if ($message === '' || mb_strlen($message) > 5000) {
    respond(422, false, 'Please enter a message (up to 5000 characters).');
}
if (preg_match_all('~https?://|www\.~i', $name . ' ' . $message) > MAX_LINKS) {
    respond(422, false, 'Please remove some links from your message.');
}

$subject = SUBJECTS[field('service')] ?? DEFAULT_SUBJECT;

// ── Forward to Formspree ──────────────────────────────────────
$forward = curl_init($config['formspree_url']);
curl_setopt_array($forward, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query([
        'name'     => $name,
        'email'    => $email,
        'message'  => $message,
        '_subject' => $subject,
    ]),
    CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    CURLOPT_REFERER        => 'https://loewenpropertyworks.ca/contact-us.html',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 15,
]);
$forwardBody = curl_exec($forward);
$status = (int) curl_getinfo($forward, CURLINFO_RESPONSE_CODE);
curl_close($forward);

if ($status !== 200) {
    error_log("lpw-contact.php: Formspree returned HTTP $status: " . substr((string) $forwardBody, 0, 300));
    respond(502, false, $fallback);
}

respond(200, true);
