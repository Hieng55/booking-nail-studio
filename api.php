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
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'cookie_secure' => !empty($_SERVER['HTTPS'])]);

const DATA_DIR = __DIR__ . '/data';
const SERVICES_FILE = DATA_DIR . '/services.json';
const BOOKINGS_FILE = DATA_DIR . '/bookings.json';

function respond(array $data, int $status = 200): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function input(): array { $raw = file_get_contents('php://input'); $data = json_decode($raw ?: '{}', true); return is_array($data) ? $data : []; }
function readJson(string $file): array { if (!file_exists($file)) return []; $handle = fopen($file, 'rb'); if (!$handle) return []; flock($handle, LOCK_SH); $raw = stream_get_contents($handle); flock($handle, LOCK_UN); fclose($handle); $data = json_decode($raw ?: '[]', true); return is_array($data) ? $data : []; }
function writeJson(string $file, array $data): bool { if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true); $handle = fopen($file, 'c+'); if (!$handle) return false; flock($handle, LOCK_EX); ftruncate($handle, 0); rewind($handle); $ok = fwrite($handle, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false; fflush($handle); flock($handle, LOCK_UN); fclose($handle); return $ok; }
function clean(string $value, int $max = 200): string { return mb_substr(trim(strip_tags($value)), 0, $max); }
function requireAdmin(): void { $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ''; if (empty($_SESSION['admin_token']) || !hash_equals($_SESSION['admin_token'], $token)) respond(['message' => 'Unauthorized'], 401); }
function validDate(string $date): bool { $d = DateTime::createFromFormat('Y-m-d', $date); return $d && $d->format('Y-m-d') === $date; }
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

if ($action === 'availability') {
    $date = clean($_GET['date'] ?? '', 10); if (!validDate($date)) respond(['message' => 'Invalid date'], 422);
    $day = (int)(new DateTime($date))->format('w'); if ($day === 0) respond(['times' => []]);
    $close = $day === 6 ? 18 : 19; $booked = [];
    foreach (readJson(BOOKINGS_FILE) as $b) if (($b['date'] ?? '') === $date && ($b['status'] ?? '') !== 'cancelled') $booked[] = $b['time'];
    $times = []; $cutoff = (new DateTime())->modify('+1 hour');
    for ($h = 10; $h < $close; $h++) for ($m = 0; $m < 60; $m += 30) { $time = sprintf('%02d:%02d', $h, $m); $slot = new DateTime("$date $time"); if (!in_array($time, $booked, true) && $slot > $cutoff) $times[] = $time; }
    respond(['times' => $times]);
}

if ($action === 'create_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = clean($body['name'] ?? '', 80); $phone = clean($body['phone'] ?? '', 30); $email = clean($body['email'] ?? '', 120); $note = clean($body['note'] ?? '', 500); $date = clean($body['date'] ?? '', 10); $time = clean($body['time'] ?? '', 5); $ids = is_array($body['serviceIds'] ?? null) ? $body['serviceIds'] : [];
    if (mb_strlen($name) < 2 || strlen(preg_replace('/\D/', '', $phone)) < 7 || !validDate($date) || !preg_match('/^\d{2}:\d{2}$/', $time) || !$ids) respond(['message' => 'Please complete all required booking details.'], 422);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['message' => 'Please enter a valid email.'], 422);
    $slot = new DateTime("$date $time"); $day = (int)$slot->format('w'); $hour = (int)$slot->format('G'); $minute = (int)$slot->format('i'); $lastDate = (new DateTime('today'))->modify('+90 days');
    if ($slot <= (new DateTime())->modify('+1 hour') || $slot > $lastDate->setTime(23, 59) || $day === 0 || $hour < 10 || $hour >= ($day === 6 ? 18 : 19) || !in_array($minute, [0, 30], true)) respond(['message' => 'That date or time is not available.'], 422);
    $selected = array_values(array_filter(readJson(SERVICES_FILE), fn($s) => in_array((string)$s['id'], array_map('strval', $ids), true) && ($s['active'] ?? true)));
    if (!$selected) respond(['message' => 'The selected services are no longer available.'], 422);
    $bookings = readJson(BOOKINGS_FILE); foreach ($bookings as $b) if (($b['date'] ?? '') === $date && ($b['time'] ?? '') === $time && ($b['status'] ?? '') !== 'cancelled') respond(['message' => 'That time was just booked. Please choose another time.'], 409);
    $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6)); $contactForPrice = count(array_filter($selected, 'hasPriceRange')) > 0; $total = $contactForPrice ? null : array_sum(array_map(fn($s) => (float)$s['price'], $selected));
    $booking = ['id' => bin2hex(random_bytes(8)), 'code' => $code, 'createdAt' => date(DATE_ATOM), 'name' => $name, 'phone' => $phone, 'email' => $email, 'note' => $note, 'date' => $date, 'time' => $time, 'services' => array_map(fn($s) => ['id'=>$s['id'],'name'=>$s['name'],'price'=>$s['price'],'priceLabel'=>$s['priceLabel']??''], $selected), 'total' => $total, 'pricingStatus' => $contactForPrice ? 'contact' : 'estimated', 'status' => 'pending'];
    $bookings[] = $booking; if (!writeJson(BOOKINGS_FILE, $bookings)) respond(['message' => 'Unable to save the appointment. Please call the salon.'], 500);
    $serviceText = implode("\n", array_map(fn($s) => '• ' . htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') . ' — ' . htmlspecialchars((string)($s['priceLabel'] ?? ('$' . $s['price'] . '+')), ENT_QUOTES, 'UTF-8'), $selected));
    $totalText = $contactForPrice ? 'Contact us' : ('$' . $total . '+');
    $message = "✨ <b>NEW BOOKING #{$code}</b>\n\n<b>Guest:</b> " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "\n<b>Phone:</b> " . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . ($email ? "\n<b>Email:</b> " . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : '') . "\n\n<b>Date:</b> {$date}\n<b>Time:</b> {$time}\n\n<b>Services:</b>\n{$serviceText}\n\n<b>Estimated total:</b> {$totalText}" . ($note ? "\n\n<b>Note:</b> " . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') : '');
    $telegramSent = telegram($config, $message); respond(['success' => true, 'booking' => ['code' => $code], 'telegramSent' => $telegramSent], 201);
}

if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$configPresent) respond(['message' => 'Create config.php before using the admin area.'], 503);
    $password = (string)($body['password'] ?? ''); $expected = (string)($config['admin_password'] ?? '');
    if ($expected === '' || !hash_equals($expected, $password)) { usleep(400000); respond(['message' => 'Incorrect password.'], 401); }
    session_regenerate_id(true); $_SESSION['admin_token'] = bin2hex(random_bytes(24)); $_SESSION['login_time'] = time(); respond(['token' => $_SESSION['admin_token']]);
}

requireAdmin();
if ($action === 'verify') respond(['success' => true]);
if ($action === 'bookings') { $date = clean($_GET['date'] ?? '', 10); $month = clean($_GET['month'] ?? '', 7); $from = clean($_GET['from'] ?? '', 10); $to = clean($_GET['to'] ?? '', 10); $items = readJson(BOOKINGS_FILE); if (validDate($from) && validDate($to) && $from <= $to) $items = array_values(array_filter($items, fn($b) => ($b['date'] ?? '') >= $from && ($b['date'] ?? '') <= $to)); elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $items = array_values(array_filter($items, fn($b) => strpos((string)($b['date'] ?? ''), $month . '-') === 0)); else $items = array_values(array_filter($items, fn($b) => ($b['date'] ?? '') === $date)); respond(['bookings' => $items]); }
if ($action === 'admin_services') respond(['services' => readJson(SERVICES_FILE)]);
if ($action === 'update_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') { $id = clean($body['id'] ?? '', 40); $status = clean($body['status'] ?? '', 20); if (!in_array($status, ['pending','confirmed','completed','cancelled'], true)) respond(['message'=>'Invalid status'],422); $items=readJson(BOOKINGS_FILE); foreach($items as &$item) if(($item['id']??'')===$id)$item['status']=$status; writeJson(BOOKINGS_FILE,$items); respond(['success'=>true]); }
if ($action === 'delete_booking' && $_SERVER['REQUEST_METHOD'] === 'POST') { $id=clean($body['id']??'',40); $items=array_values(array_filter(readJson(BOOKINGS_FILE),fn($b)=>($b['id']??'')!==$id)); writeJson(BOOKINGS_FILE,$items); respond(['success'=>true]); }
if ($action === 'save_service' && $_SERVER['REQUEST_METHOD'] === 'POST') { $name=clean($body['name']??'',120);$category=clean($body['category']??'',80);$price=(float)($body['price']??0);$duration=(int)($body['duration']??30);if($name===''||$category===''||$price<0||$duration<5)respond(['message'=>'Please complete all service fields.'],422);$items=readJson(SERVICES_FILE);$id=clean($body['id']??'',80)?:strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',$name),'-')).'-'.substr(bin2hex(random_bytes(2)),0,4);$service=['id'=>$id,'category'=>$category,'name'=>$name,'price'=>$price,'priceLabel'=>clean($body['priceLabel']??'',20),'duration'=>$duration,'active'=>(bool)($body['active']??true)];$found=false;foreach($items as &$item)if((string)$item['id']===$id){$item=$service;$found=true;}if(!$found)$items[]=$service;writeJson(SERVICES_FILE,$items);respond(['success'=>true,'service'=>$service]); }
if ($action === 'delete_service' && $_SERVER['REQUEST_METHOD'] === 'POST') { $id=clean($body['id']??'',80);$items=array_values(array_filter(readJson(SERVICES_FILE),fn($s)=>(string)$s['id']!==$id));writeJson(SERVICES_FILE,$items);respond(['success'=>true]); }
respond(['message' => 'Not found'], 404);
