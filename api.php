<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$configFile = __DIR__ . '/config.php';
$configPresent = file_exists($configFile);
$config = $configPresent ? require $configFile : [
    'admin_password' => 'change-me-now',
    'telegram_bot_token' => '',
    'telegram_chat_id' => '',
    'timezone' => 'America/New_York',
];
date_default_timezone_set($config['timezone'] ?? 'America/New_York');
session_name('royal_nails_admin');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'cookie_secure' => !empty($_SERVER['HTTPS'])]);

const DATA_DIR = __DIR__ . '/data';
const SERVICES_FILE = DATA_DIR . '/services.json';
const BOOKINGS_FILE = DATA_DIR . '/bookings.json';
const LOGIN_ATTEMPTS_FILE = DATA_DIR . '/login_attempts.json';
const BOOKING_RATE_FILE = DATA_DIR . '/booking_rate.json';
const SETTINGS_FILE = DATA_DIR . '/settings.json';
const CATEGORIES_FILE = DATA_DIR . '/categories.json';
const LOGO_UPLOAD_DIR = __DIR__ . '/assets/uploads';

function respond(array $data, int $status = 200): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function input(): array { $raw = file_get_contents('php://input'); $data = json_decode($raw ?: '{}', true); return is_array($data) ? $data : []; }
function readJson(string $file): array { if (!file_exists($file)) return []; $handle = fopen($file, 'rb'); if (!$handle) return []; flock($handle, LOCK_SH); $raw = stream_get_contents($handle); flock($handle, LOCK_UN); fclose($handle); $data = json_decode($raw ?: '[]', true); return is_array($data) ? $data : []; }
function writeJson(string $file, array $data): bool { if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true); $handle = fopen($file, 'c+'); if (!$handle) return false; flock($handle, LOCK_EX); ftruncate($handle, 0); rewind($handle); $ok = fwrite($handle, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false; fflush($handle); flock($handle, LOCK_UN); fclose($handle); return $ok; }
function mutateJson(string $file, callable $mutator, bool $backup = false): bool { if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true); $handle = fopen($file, 'c+'); if (!$handle) return false; if (!flock($handle, LOCK_EX)) { fclose($handle); return false; } rewind($handle); $raw = stream_get_contents($handle); $data = json_decode($raw ?: '[]', true); if (!is_array($data)) $data = []; $updated = $mutator($data); if (!is_array($updated)) { flock($handle, LOCK_UN); fclose($handle); return false; } if ($backup && trim((string)$raw) !== '') @file_put_contents(preg_replace('/\.json$/', '.backup.json', $file), $raw, LOCK_EX); $encoded = json_encode($updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ftruncate($handle, 0); rewind($handle); $ok = $encoded !== false && fwrite($handle, $encoded) !== false; fflush($handle); flock($handle, LOCK_UN); fclose($handle); return $ok; }
function clean(string $value, int $max = 200): string { return mb_substr(trim(strip_tags($value)), 0, $max); }
function destroyAdminSession(): void { $_SESSION = []; if (ini_get('session.use_cookies')) { $params = session_get_cookie_params(); setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']); } session_destroy(); }
function requireAdmin(): void { global $config; $token = (string)($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ''); $now = time(); $idle = max(300, (int)($config['session_idle_timeout'] ?? 1800)); $absolute = max($idle, (int)($config['session_absolute_timeout'] ?? 28800)); $expired = empty($_SESSION['login_time']) || empty($_SESSION['last_activity']) || $now - (int)$_SESSION['last_activity'] > $idle || $now - (int)$_SESSION['login_time'] > $absolute; if ($expired || empty($_SESSION['admin_token']) || $token === '' || !hash_equals((string)$_SESSION['admin_token'], $token)) { if ($expired && session_status() === PHP_SESSION_ACTIVE) destroyAdminSession(); respond(['message' => $expired ? 'Session expired.' : 'Unauthorized'], 401); } $_SESSION['last_activity'] = $now; }
function loginAttemptKey(): string { return hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown')); }
function loginRetryAfter(array $config): int { $entry = readJson(LOGIN_ATTEMPTS_FILE)[loginAttemptKey()] ?? []; return max(0, (int)($entry['blockedUntil'] ?? 0) - time()); }
function recordLoginFailure(array $config): void { $now = time(); $key = loginAttemptKey(); $max = max(3, (int)($config['login_max_attempts'] ?? 5)); $lock = max(60, (int)($config['login_lockout_seconds'] ?? 900)); mutateJson(LOGIN_ATTEMPTS_FILE, function($items) use ($now, $key, $max, $lock) { foreach ($items as $id => $entry) if ($now - (int)($entry['lastAt'] ?? 0) > 86400) unset($items[$id]); $entry = $items[$key] ?? ['attempts' => 0, 'firstAt' => $now]; if ($now - (int)($entry['firstAt'] ?? $now) > $lock) $entry = ['attempts' => 0, 'firstAt' => $now]; $entry['attempts'] = (int)($entry['attempts'] ?? 0) + 1; $entry['lastAt'] = $now; if ($entry['attempts'] >= $max) $entry['blockedUntil'] = $now + $lock; $items[$key] = $entry; return $items; }); }
function clearLoginFailures(): void { $key = loginAttemptKey(); mutateJson(LOGIN_ATTEMPTS_FILE, function($items) use ($key) { unset($items[$key]); return $items; }); }
function defaultSettings(): array { return ['businessName'=>'Royal Nails & Spa','phone'=>'(401) 383-2387','address'=>'1450 Atwood Avenue, Suite 9, Johnston, RI 02919','logoUrl'=>'assets/images/nail-studio-logo.png','hours'=>['0'=>['open'=>false,'start'=>'10:00','end'=>'19:00'],'1'=>['open'=>true,'start'=>'10:00','end'=>'19:00'],'2'=>['open'=>true,'start'=>'10:00','end'=>'19:00'],'3'=>['open'=>true,'start'=>'10:00','end'=>'19:00'],'4'=>['open'=>true,'start'=>'10:00','end'=>'19:00'],'5'=>['open'=>true,'start'=>'10:00','end'=>'19:00'],'6'=>['open'=>true,'start'=>'10:00','end'=>'18:00']]]; }
function getSettings(): array { $stored = readJson(SETTINGS_FILE); $defaults = defaultSettings(); $settings = array_merge($defaults, $stored); $settings['hours'] = array_replace($defaults['hours'], is_array($stored['hours'] ?? null) ? $stored['hours'] : []); return $settings; }
function validTimeValue(string $time): bool { return preg_match('/^(?:[01]\d|2[0-3]):(?:00|30)$/', $time) === 1; }
function getCategories(): array { $categories = array_values(array_filter(array_map(fn($value) => clean((string)$value, 80), readJson(CATEGORIES_FILE)))); if (!$categories && !file_exists(CATEGORIES_FILE)) $categories = ['Nail Enhancements','Dipping Powder','Additional Services','Kid Services (10 & Under)','Waxing']; return array_values(array_unique($categories)); }
function bookingRetryAfter(array $config): int { $now = time(); $window = max(60, (int)($config['booking_rate_window'] ?? 600)); $max = max(1, (int)($config['booking_max_submissions'] ?? 5)); $timestamps = readJson(BOOKING_RATE_FILE)[loginAttemptKey()] ?? []; if (!is_array($timestamps)) return 0; $recent = array_values(array_filter($timestamps, fn($at) => $now - (int)$at < $window)); return count($recent) >= $max ? max(1, (int)$recent[0] + $window - $now) : 0; }
function recordBookingSubmission(array $config): void { $now = time(); $window = max(60, (int)($config['booking_rate_window'] ?? 600)); $key = loginAttemptKey(); mutateJson(BOOKING_RATE_FILE, function($items) use ($now, $window, $key) { foreach ($items as $id => $timestamps) { if (!is_array($timestamps)) { unset($items[$id]); continue; } $items[$id] = array_values(array_filter($timestamps, fn($at) => $now - (int)$at < $window)); if (!$items[$id]) unset($items[$id]); } $items[$key] = $items[$key] ?? []; $items[$key][] = $now; return $items; }); }
function validDate(string $date): bool { $d = DateTime::createFromFormat('Y-m-d', $date); return $d && $d->format('Y-m-d') === $date; }
function customerBookingView(array $booking): array { return ['code'=>$booking['code']??'','name'=>$booking['name']??'','date'=>$booking['date']??'','time'=>$booking['time']??'','status'=>$booking['status']??'pending','services'=>array_map(fn($service)=>['name'=>$service['name']??'','priceLabel'=>$service['priceLabel']??'','price'=>$service['price']??0], is_array($booking['services']??null)?$booking['services']:[]),'total'=>$booking['total']??null,'finalTotal'=>$booking['finalTotal']??null,'pricingStatus'=>$booking['pricingStatus']??'estimated','changeRequest'=>$booking['changeRequest']??null,'updatedAt'=>$booking['updatedAt']??$booking['createdAt']??'']; }
function customerBookingByAccess(string $code, string $token): ?array { if ($code === '' || strlen($token) < 32) return null; $hash = hash('sha256', $token); foreach (readJson(BOOKINGS_FILE) as $booking) if (hash_equals((string)($booking['code']??''), $code) && !empty($booking['manageTokenHash']) && hash_equals((string)$booking['manageTokenHash'], $hash)) return $booking; return null; }
function validateAppointmentSlot(string $date, string $time): bool { if (!validDate($date) || !preg_match('/^(?:[01]\d|2[0-3]):(?:00|30)$/', $time)) return false; $slot = new DateTime("$date $time"); $day = (int)$slot->format('w'); $lastDate = (new DateTime('today'))->modify('+90 days')->setTime(23,59); $hours = getSettings()['hours'][(string)$day]??null; $start=(string)($hours['start']??''); $end=(string)($hours['end']??''); return $slot > (new DateTime())->modify('+1 hour') && $slot <= $lastDate && $hours && !empty($hours['open']) && validTimeValue($start) && validTimeValue($end) && $time >= $start && $time < $end; }
function hasPriceRange(array $service): bool { return preg_match('/\$\s*\d+(?:\.\d+)?\s*[-–—]\s*\$?\s*\d+(?:\.\d+)?/u', (string)($service['priceLabel'] ?? '')) === 1; }
function telegram(array $config, string $message): bool {
    $token = trim((string)($config['telegram_bot_token'] ?? '')); $chat = trim((string)($config['telegram_chat_id'] ?? ''));
    if ($token === '' || $chat === '') return false;
    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $payload = http_build_query(['chat_id' => $chat, 'text' => $message, 'parse_mode' => 'HTML']);
    if (function_exists('curl_init')) { $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true]); $result = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return $result !== false && $code === 200; }
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $payload, 'timeout' => 8]]); return @file_get_contents($url, false, $context) !== false;
}

if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0755, true);
if (!file_exists(BOOKINGS_FILE)) writeJson(BOOKINGS_FILE, []);
$body = $_SERVER['REQUEST_METHOD'] === 'POST' ? input() : [];
$action = $_GET['action'] ?? $body['action'] ?? '';

if ($action === 'services') { $services = array_values(array_filter(readJson(SERVICES_FILE), fn($s) => ($s['active'] ?? true) === true)); respond(['services' => $services]); }
if ($action === 'settings') respond(['settings' => getSettings(), 'todayDay' => (int)date('w')]);

if ($action === 'availability') {
    $date = clean($_GET['date'] ?? '', 10); if (!validDate($date)) respond(['message' => 'Invalid date'], 422);
    $day = (int)(new DateTime($date))->format('w'); $hours = getSettings()['hours'][(string)$day] ?? null; if (!$hours || empty($hours['open'])) respond(['times' => []]);
    $start = (string)($hours['start'] ?? '10:00'); $end = (string)($hours['end'] ?? '19:00'); if (!validTimeValue($start) || !validTimeValue($end) || $start >= $end) respond(['times' => []]);
    $times = []; $cutoff = (new DateTime())->modify('+1 hour');
    for ($slot = new DateTime("$date $start"), $closing = new DateTime("$date $end"); $slot < $closing; $slot->modify('+30 minutes')) { if ($slot > $cutoff) $times[] = $slot->format('H:i'); }
    respond(['times' => $times]);
}

if ($action === 'create_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $retryAfter = bookingRetryAfter($config); if ($retryAfter > 0) { header('Retry-After: ' . $retryAfter); respond(['message' => 'Too many booking requests. Please wait a few minutes or call the salon.', 'retryAfter' => $retryAfter], 429); }
    $name = clean($body['name'] ?? '', 80); $phone = clean($body['phone'] ?? '', 30); $email = clean($body['email'] ?? '', 120); $note = clean($body['note'] ?? '', 500); $date = clean($body['date'] ?? '', 10); $time = clean($body['time'] ?? '', 5); $ids = is_array($body['serviceIds'] ?? null) ? $body['serviceIds'] : [];
    if (mb_strlen($name) < 2 || strlen(preg_replace('/\D/', '', $phone)) < 7 || !validDate($date) || !preg_match('/^\d{2}:\d{2}$/', $time) || !$ids) respond(['message' => 'Please complete all required booking details.'], 422);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['message' => 'Please enter a valid email.'], 422);
    $slot = new DateTime("$date $time"); $day = (int)$slot->format('w'); $minute = (int)$slot->format('i'); $lastDate = (new DateTime('today'))->modify('+90 days'); $hours = getSettings()['hours'][(string)$day] ?? null; $start = (string)($hours['start'] ?? ''); $end = (string)($hours['end'] ?? '');
    if ($slot <= (new DateTime())->modify('+1 hour') || $slot > $lastDate->setTime(23, 59) || !$hours || empty($hours['open']) || !validTimeValue($start) || !validTimeValue($end) || $time < $start || $time >= $end || !in_array($minute, [0, 30], true)) respond(['message' => 'That date or time is not available.'], 422);
    $selected = array_values(array_filter(readJson(SERVICES_FILE), fn($s) => in_array((string)$s['id'], array_map('strval', $ids), true) && ($s['active'] ?? true)));
    if (!$selected) respond(['message' => 'The selected services are no longer available.'], 422);
    $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6)); $contactForPrice = count(array_filter($selected, 'hasPriceRange')) > 0; $total = $contactForPrice ? null : array_sum(array_map(fn($s) => (float)$s['price'], $selected));
    $manageToken = bin2hex(random_bytes(32)); $booking = ['id' => bin2hex(random_bytes(8)), 'code' => $code, 'manageTokenHash'=>hash('sha256',$manageToken), 'createdAt' => date(DATE_ATOM), 'updatedAt'=>date(DATE_ATOM), 'name' => $name, 'phone' => $phone, 'email' => $email, 'note' => $note, 'date' => $date, 'time' => $time, 'services' => array_map(fn($s) => ['id'=>$s['id'],'name'=>$s['name'],'price'=>$s['price'],'priceLabel'=>$s['priceLabel']??''], $selected), 'total' => $total, 'finalTotal' => null, 'pricingStatus' => $contactForPrice ? 'contact' : 'estimated', 'status' => 'pending'];
    if (!mutateJson(BOOKINGS_FILE, function($items) use ($booking) { $items[] = $booking; return $items; }, true)) respond(['message' => 'Unable to save the appointment. Please call the salon.'], 500);
    recordBookingSubmission($config);
    $serviceText = implode("\n", array_map(fn($s) => '• ' . htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') . ' — ' . htmlspecialchars((string)($s['priceLabel'] ?? ('$' . $s['price'] . '+')), ENT_QUOTES, 'UTF-8'), $selected));
    $totalText = $contactForPrice ? 'Contact us' : ('$' . $total . '+');
    $message = "✨ <b>NEW BOOKING #{$code}</b>\n\n<b>Guest:</b> " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "\n<b>Phone:</b> " . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . ($email ? "\n<b>Email:</b> " . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : '') . "\n\n<b>Date:</b> {$date}\n<b>Time:</b> {$time}\n\n<b>Services:</b>\n{$serviceText}\n\n<b>Estimated total:</b> {$totalText}" . ($note ? "\n\n<b>Note:</b> " . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') : '');
    $telegramSent = telegram($config, $message); respond(['success' => true, 'booking' => customerBookingView($booking), 'manageToken'=>$manageToken, 'telegramSent' => $telegramSent], 201);
}

if ($action === 'customer_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') { $code = strtoupper(clean((string)($body['code']??''),12)); $token = clean((string)($body['manageToken']??''),128); $booking = customerBookingByAccess($code,$token); if (!$booking) respond(['message'=>'Appointment access is invalid or expired.'],404); respond(['booking'=>customerBookingView($booking)]); }
if ($action === 'customer_reschedule' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = strtoupper(clean((string)($body['code']??''),12)); $token = clean((string)($body['manageToken']??''),128); $date = clean((string)($body['date']??''),10); $time = clean((string)($body['time']??''),5); $booking = customerBookingByAccess($code,$token); if (!$booking) respond(['message'=>'Appointment access is invalid or expired.'],404);
    if (!in_array((string)($booking['status']??'pending'),['pending','confirmed'],true)) respond(['message'=>'This appointment can no longer be changed online. Please call the salon.'],409); if (!validateAppointmentSlot($date,$time)) respond(['message'=>'Please choose an available future date and time.'],422); if (($booking['date']??'')===$date && ($booking['time']??'')===$time) respond(['message'=>'Please choose a different date or time.'],422);
    $retryAfter = bookingRetryAfter($config); if ($retryAfter > 0) { header('Retry-After: '.$retryAfter); respond(['message'=>'Too many requests. Please wait a few minutes before changing the appointment again.'],429); }
    $previousDate=(string)($booking['date']??''); $previousTime=(string)($booking['time']??''); $bookingId=(string)($booking['id']??''); $updated=null; $ok=mutateJson(BOOKINGS_FILE,function($items)use($bookingId,$date,$time,$previousDate,$previousTime,&$updated){foreach($items as &$item)if((string)($item['id']??'')===$bookingId){$item['changeRequest']=['previousDate'=>$previousDate,'previousTime'=>$previousTime,'requestedDate'=>$date,'requestedTime'=>$time,'requestedAt'=>date(DATE_ATOM)];$item['date']=$date;$item['time']=$time;$item['status']='pending';$item['updatedAt']=date(DATE_ATOM);$updated=$item;break;}return $items;},true); if(!$ok||!$updated)respond(['message'=>'Unable to update the appointment. Please call the salon.'],500);
    recordBookingSubmission($config); $safeName=htmlspecialchars((string)($updated['name']??''),ENT_QUOTES,'UTF-8'); $message="<b>BOOKING CHANGE REQUEST #{$code}</b>\n\n<b>Guest:</b> {$safeName}\n<b>Previous:</b> {$previousDate} {$previousTime}\n<b>Requested:</b> {$date} {$time}\n\nStatus has returned to <b>Pending</b>."; $telegramSent=telegram($config,$message); respond(['success'=>true,'booking'=>customerBookingView($updated),'telegramSent'=>$telegramSent]);
}

if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$configPresent) respond(['message' => 'Create config.php before using the admin area.'], 503);
    $retryAfter = loginRetryAfter($config); if ($retryAfter > 0) { header('Retry-After: ' . $retryAfter); respond(['message' => 'Too many sign-in attempts. Please try again later.', 'retryAfter' => $retryAfter], 429); }
    $password = (string)($body['password'] ?? ''); $expected = (string)($config['admin_password'] ?? '');
    if ($expected === '' || !hash_equals($expected, $password)) { recordLoginFailure($config); usleep(500000); respond(['message' => 'Incorrect password.'], 401); }
    clearLoginFailures(); session_regenerate_id(true); $_SESSION['admin_token'] = bin2hex(random_bytes(24)); $_SESSION['login_time'] = time(); $_SESSION['last_activity'] = time(); respond(['token' => $_SESSION['admin_token']]);
}

if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') { requireAdmin(); destroyAdminSession(); respond(['success' => true]); }

requireAdmin();
if ($action === 'verify') respond(['success' => true]);
if ($action === 'bookings') { $date = clean($_GET['date'] ?? '', 10); $month = clean($_GET['month'] ?? '', 7); $from = clean($_GET['from'] ?? '', 10); $to = clean($_GET['to'] ?? '', 10); $items = readJson(BOOKINGS_FILE); if (validDate($from) && validDate($to) && $from <= $to) $items = array_values(array_filter($items, fn($b) => ($b['date'] ?? '') >= $from && ($b['date'] ?? '') <= $to)); elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $items = array_values(array_filter($items, fn($b) => strpos((string)($b['date'] ?? ''), $month . '-') === 0)); else $items = array_values(array_filter($items, fn($b) => ($b['date'] ?? '') === $date)); respond(['bookings' => $items]); }
if ($action === 'admin_services') respond(['services' => readJson(SERVICES_FILE)]);
if ($action === 'admin_categories') respond(['categories' => getCategories()]);
if ($action === 'save_category' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $oldName = clean((string)($body['oldName'] ?? ''),80); $name = clean((string)($body['name'] ?? ''),80); if ($name === '') respond(['message'=>'Category name is required.'],422); $categories = getCategories();
    $serviceIds = is_array($body['serviceIds'] ?? null) ? array_values(array_unique(array_map('strval', $body['serviceIds']))) : []; $catalog = readJson(SERVICES_FILE); $validIds = array_map(fn($service) => (string)($service['id'] ?? ''), $catalog); foreach ($serviceIds as $serviceId) if (!in_array($serviceId, $validIds, true)) respond(['message'=>'One or more selected services are invalid.'],422);
    foreach ($categories as $category) if (mb_strtolower($category) === mb_strtolower($name) && $category !== $oldName) respond(['message'=>'This category already exists.'],409);
    if ($oldName === '') { $categories[] = $name; }
    else { $index = array_search($oldName, $categories, true); if ($index === false) respond(['message'=>'Category not found.'],404); $categories[$index] = $name; }
    if ($oldName !== $name || $serviceIds) { $ok = mutateJson(SERVICES_FILE, function($items) use ($oldName, $name, $serviceIds) { foreach ($items as &$item) { if ($oldName !== '' && ($item['category'] ?? '') === $oldName) $item['category'] = $name; if (in_array((string)($item['id'] ?? ''), $serviceIds, true)) $item['category'] = $name; } return $items; }); if (!$ok) respond(['message'=>'Unable to update services in this category.'],500); }
    if (!writeJson(CATEGORIES_FILE, array_values(array_unique($categories)))) respond(['message'=>'Unable to save category.'],500); respond(['success'=>true,'categories'=>array_values(array_unique($categories))]);
}
if ($action === 'delete_category' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = clean((string)($body['name'] ?? ''),80); if ($name === '') respond(['message'=>'Category is required.'],422); $currentCategories = getCategories(); if (count($currentCategories) <= 1) respond(['message'=>'At least one category is required.'],409); foreach (readJson(SERVICES_FILE) as $service) if (($service['category'] ?? '') === $name) respond(['message'=>'Move or delete the services in this category first.'],409); $categories = array_values(array_filter($currentCategories, fn($category) => $category !== $name)); if (count($categories) === count($currentCategories)) respond(['message'=>'Category not found.'],404); if (!writeJson(CATEGORIES_FILE, $categories)) respond(['message'=>'Unable to delete category.'],500); respond(['success'=>true,'categories'=>$categories]);
}
if ($action === 'admin_settings') respond(['settings' => getSettings()]);
if ($action === 'upload_logo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['logo'] ?? null; if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) respond(['message'=>'Please choose a valid logo image.'],422);
    $size = (int)($file['size'] ?? 0); if ($size < 1 || $size > 3 * 1024 * 1024) respond(['message'=>'Logo must be smaller than 3 MB.'],422);
    $temporary = (string)($file['tmp_name'] ?? ''); if ($temporary === '' || !is_uploaded_file($temporary)) respond(['message'=>'Invalid uploaded file.'],422);
    $mime = ''; if (function_exists('finfo_open')) { $finfo = finfo_open(FILEINFO_MIME_TYPE); if ($finfo) { $mime = (string)finfo_file($finfo, $temporary); finfo_close($finfo); } } if ($mime === '' && function_exists('mime_content_type')) $mime = (string)(mime_content_type($temporary) ?: ''); $allowed = ['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp']; if (!isset($allowed[$mime])) respond(['message'=>'Use a PNG, JPG or WebP image.'],422);
    $dimensions = @getimagesize($temporary); if (!$dimensions || $dimensions[0] < 32 || $dimensions[1] < 32 || $dimensions[0] > 4000 || $dimensions[1] > 4000) respond(['message'=>'Logo dimensions must be between 32 and 4000 pixels.'],422);
    if (!is_dir(LOGO_UPLOAD_DIR) && !mkdir(LOGO_UPLOAD_DIR, 0755, true)) respond(['message'=>'Unable to create the logo folder.'],500);
    $filename = 'salon-logo-' . substr(hash_file('sha256', $temporary), 0, 16) . '.' . $allowed[$mime]; $target = LOGO_UPLOAD_DIR . '/' . $filename; if (!move_uploaded_file($temporary, $target)) respond(['message'=>'Unable to save the logo image.'],500);
    $settings = getSettings(); $previous = (string)($settings['logoUrl'] ?? ''); $settings['logoUrl'] = 'assets/uploads/' . $filename; if (!writeJson(SETTINGS_FILE, $settings)) { @unlink($target); respond(['message'=>'Unable to update the salon logo.'],500); }
    if ($previous !== $settings['logoUrl'] && strpos($previous, 'assets/uploads/salon-logo-') === 0) { $oldFile = LOGO_UPLOAD_DIR . '/' . basename($previous); if (is_file($oldFile)) @unlink($oldFile); }
    respond(['success'=>true,'logoUrl'=>$settings['logoUrl']]);
}
if ($action === 'save_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $businessName = clean((string)($body['businessName'] ?? ''), 100); $phone = clean((string)($body['phone'] ?? ''), 30); $address = clean((string)($body['address'] ?? ''), 200); $inputHours = is_array($body['hours'] ?? null) ? $body['hours'] : [];
    if ($businessName === '' || strlen(preg_replace('/\D/', '', $phone)) < 7 || $address === '') respond(['message'=>'Please complete the contact information.'],422);
    $hours = []; for ($day = 0; $day <= 6; $day++) { $entry = is_array($inputHours[(string)$day] ?? null) ? $inputHours[(string)$day] : []; $open = (bool)($entry['open'] ?? false); $start = clean((string)($entry['start'] ?? '10:00'),5); $end = clean((string)($entry['end'] ?? '19:00'),5); if (!validTimeValue($start) || !validTimeValue($end) || ($open && $start >= $end)) respond(['message'=>'Each open day needs valid opening and closing times.'],422); $hours[(string)$day] = ['open'=>$open,'start'=>$start,'end'=>$end]; }
    $settings = ['businessName'=>$businessName,'phone'=>$phone,'address'=>$address,'logoUrl'=>(string)(getSettings()['logoUrl'] ?? defaultSettings()['logoUrl']),'hours'=>$hours]; if (!writeJson(SETTINGS_FILE, $settings)) respond(['message'=>'Unable to save settings.'],500); respond(['success'=>true,'settings'=>$settings]);
}
if ($action === 'update_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') { $id = clean($body['id'] ?? '', 40); $status = clean($body['status'] ?? '', 20); if (!in_array($status, ['pending','confirmed','completed','cancelled'], true)) respond(['message'=>'Invalid status'],422); $ok = mutateJson(BOOKINGS_FILE, function($items) use ($id, $status) { foreach ($items as &$item) if (($item['id'] ?? '') === $id) { $item['status'] = $status; $item['updatedAt']=date(DATE_ATOM); if ($status !== 'pending' && is_array($item['changeRequest']??null)) { $item['changeRequest']['resolvedAt']=date(DATE_ATOM); $item['changeRequest']['resolvedStatus']=$status; } } return $items; }, true); if (!$ok) respond(['message'=>'Unable to update appointment.'],500); respond(['success'=>true]); }
if ($action === 'update_booking_details' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = clean((string)($body['id'] ?? ''), 40); $name = clean((string)($body['name'] ?? ''), 80); $phone = clean((string)($body['phone'] ?? ''), 30); $email = clean((string)($body['email'] ?? ''), 120); $date = clean((string)($body['date'] ?? ''), 10); $time = clean((string)($body['time'] ?? ''), 5); $note = clean((string)($body['note'] ?? ''), 500); $rawTotal = $body['finalTotal'] ?? null;
    if ($id === '' || mb_strlen($name) < 2 || strlen(preg_replace('/\D/', '', $phone)) < 7 || !validDate($date) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) respond(['message'=>'Please complete the booking details.'],422);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['message'=>'Please enter a valid email.'],422);
    $serviceIds = is_array($body['serviceIds'] ?? null) ? array_values(array_unique(array_map('strval', $body['serviceIds']))) : []; if (!$serviceIds) respond(['message'=>'Select at least one service.'],422);
    $existing = null; foreach (readJson(BOOKINGS_FILE) as $booking) if (($booking['id'] ?? '') === $id) { $existing = $booking; break; } if (!$existing) respond(['message'=>'Appointment not found.'],404);
    $catalog = readJson(SERVICES_FILE); foreach (($existing['services'] ?? []) as $oldService) if (!array_filter($catalog, fn($service) => (string)($service['id'] ?? '') === (string)($oldService['id'] ?? ''))) $catalog[] = $oldService;
    $selected = array_values(array_filter($catalog, fn($service) => in_array((string)($service['id'] ?? ''), $serviceIds, true))); if (count($selected) !== count($serviceIds)) respond(['message'=>'One or more services are invalid.'],422);
    $contactForPrice = count(array_filter($selected, 'hasPriceRange')) > 0; $total = $contactForPrice ? null : array_sum(array_map(fn($service) => (float)($service['price'] ?? 0), $selected)); $bookingServices = array_map(fn($service) => ['id'=>$service['id'],'name'=>$service['name'],'price'=>$service['price']??0,'priceLabel'=>$service['priceLabel']??''], $selected);
    $finalTotal = ($rawTotal === '' || $rawTotal === null) ? null : filter_var($rawTotal, FILTER_VALIDATE_FLOAT); if ($finalTotal === false || ($finalTotal !== null && ($finalTotal < 0 || $finalTotal > 100000))) respond(['message'=>'Invalid final price.'],422);
    $found = false; $ok = mutateJson(BOOKINGS_FILE, function($items) use ($id, $name, $phone, $email, $date, $time, $note, $bookingServices, $total, $contactForPrice, $finalTotal, &$found) { foreach ($items as &$item) if (($item['id'] ?? '') === $id) { $item['name'] = $name; $item['phone'] = $phone; $item['email'] = $email; $item['date'] = $date; $item['time'] = $time; $item['services'] = $bookingServices; $item['total'] = $total; $item['note'] = $note; $item['finalTotal'] = $finalTotal; $item['pricingStatus'] = $finalTotal !== null ? 'final' : ($contactForPrice ? 'contact' : 'estimated'); $found = true; break; } return $items; }, true);
    if (!$ok) respond(['message'=>'Unable to update appointment.'],500); if (!$found) respond(['message'=>'Appointment not found.'],404); respond(['success'=>true]);
}
if ($action === 'delete_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') { $id=clean($body['id']??'',40); $ok = mutateJson(BOOKINGS_FILE, fn($items) => array_values(array_filter($items, fn($b) => ($b['id'] ?? '') !== $id)), true); if (!$ok) respond(['message'=>'Unable to delete appointment.'],500); respond(['success'=>true]); }
if ($action === 'save_service' && $_SERVER['REQUEST_METHOD'] === 'POST') { $name=clean($body['name']??'',120);$category=clean($body['category']??'',80);$price=(float)($body['price']??0);$duration=(int)($body['duration']??30);if($name===''||$category===''||$price<0||$duration<5)respond(['message'=>'Please complete all service fields.'],422);if(!in_array($category,getCategories(),true))respond(['message'=>'Please choose a valid category.'],422);$id=clean($body['id']??'',80)?:strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',$name),'-')).'-'.substr(bin2hex(random_bytes(2)),0,4);$service=['id'=>$id,'category'=>$category,'name'=>$name,'price'=>$price,'priceLabel'=>clean($body['priceLabel']??'',20),'duration'=>$duration,'active'=>(bool)($body['active']??true)];$ok=mutateJson(SERVICES_FILE,function($items)use($id,$service){$found=false;foreach($items as &$item)if((string)$item['id']===$id){$item=$service;$found=true;}if(!$found)$items[]=$service;return $items;});if(!$ok)respond(['message'=>'Unable to save service.'],500);respond(['success'=>true,'service'=>$service]); }
if ($action === 'delete_service' && $_SERVER['REQUEST_METHOD'] === 'POST') { $id=clean($body['id']??'',80);$ok=mutateJson(SERVICES_FILE,fn($items)=>array_values(array_filter($items,fn($s)=>(string)$s['id']!==$id)));if(!$ok)respond(['message'=>'Unable to delete service.'],500);respond(['success'=>true]); }
respond(['message' => 'Not found'], 404);
