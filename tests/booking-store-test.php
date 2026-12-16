<?php
declare(strict_types=1);

$testDir = sys_get_temp_dir() . '/nail-booking-store-' . bin2hex(random_bytes(6));
if (!mkdir($testDir, 0700, true) && !is_dir($testDir)) throw new RuntimeException('Unable to create test directory.');
define('DATA_DIR', $testDir);
define('BOOKINGS_FILE', DATA_DIR . '/bookings.json');
define('BOOKINGS_VERSION_FILE', DATA_DIR . '/bookings.version');
$config = ['booking_storage'=>'json','booking_json_soft_limit_mb'=>20];

function readJson(string $file): array { $decoded=json_decode((string)@file_get_contents($file),true);return is_array($decoded)?$decoded:[]; }
function writeJson(string $file,array $data): bool { return file_put_contents($file,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES))!==false; }
function mutateJson(string $file,callable $mutator,bool $backup=false): bool { $items=readJson($file);$updated=$mutator($items);if(!is_array($updated))return false;if($backup&&is_file($file))copy($file,preg_replace('/\.json$/','.backup.json',$file));$ok=writeJson($file,$updated);if($ok)file_put_contents(BOOKINGS_VERSION_FILE,(string)microtime(true));return$ok; }
function normalizePhone(string $value): string { return preg_replace('/\D/','',$value)??''; }
function customerCanViewBooking(array $booking): bool { return in_array((string)($booking['status']??'pending'),['pending','confirmed'],true); }
function assertSameValue($expected,$actual,string $message): void { if($expected!==$actual)throw new RuntimeException($message.' Expected '.var_export($expected,true).', got '.var_export($actual,true)); }

register_shutdown_function(function()use($testDir): void { foreach(glob($testDir.'/*')?:[] as $file)if(is_file($file))unlink($file);@rmdir($testDir); });
require dirname(__DIR__) . '/booking-store.php';

bookingStoreInitialize();
$booking=[
    'id'=>'test-id','code'=>'ABC123','createdAt'=>date(DATE_ATOM),'updatedAt'=>date(DATE_ATOM),'name'=>'Test Guest','phone'=>'(401) 555-0100','email'=>'test@example.com','note'=>'',
    'date'=>date('Y-m-d',strtotime('+2 days')),'time'=>'10:00','originalDate'=>date('Y-m-d',strtotime('+2 days')),'originalTime'=>'10:00',
    'services'=>[['id'=>'gel','name'=>'Gel','price'=>40,'priceLabel'=>'$40+']],'originalServices'=>[['id'=>'gel','name'=>'Gel','price'=>40,'priceLabel'=>'$40+']],
    'customerEditCount'=>0,'changeHistory'=>[],'total'=>40,'finalTotal'=>null,'pricingStatus'=>'estimated','status'=>'pending',
    'manageTokenHash'=>str_repeat('a',64),'manageTokenHashes'=>[str_repeat('a',64)],
];

assertSameValue(true,bookingStoreInsert($booking),'Insert failed.');
assertSameValue(true,bookingStoreCodeExists('ABC123'),'Code lookup failed.');
assertSameValue('Test Guest',bookingStoreFindById('test-id')['name']??null,'ID lookup failed.');
assertSameValue(1,count(bookingStoreAll(['search'=>'5550100'])),'Phone search failed.');
assertSameValue(1,bookingStoreStats()['active'],'Active count failed.');
$result=bookingStoreMutateById('test-id',function(array $item): array {$item['status']='completed';$item['updatedAt']=date(DATE_ATOM);return$item;});
assertSameValue(true,$result['changed'],'Mutation failed.');
assertSameValue(null,bookingStoreFindByCode('ABC123',true),'Completed booking remained customer-visible.');
assertSameValue(0,bookingStoreStats()['active'],'Completed booking remained active.');
assertSameValue(true,bookingStoreDelete('test-id'),'Delete failed.');
assertSameValue(0,bookingStoreStats()['total'],'Delete did not remove booking.');
assertSameValue(24,count(bookingStoreSqlValues($booking)),'SQL value mapping is incomplete.');

echo "booking-store tests passed\n";
