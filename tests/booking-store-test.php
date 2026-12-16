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
$newerBooking=$booking;$newerBooking['id']='newer-id';$newerBooking['code']='NEW456';$newerBooking['createdAt']=date(DATE_ATOM,strtotime('+1 minute'));$newerBooking['updatedAt']=$newerBooking['createdAt'];
assertSameValue(true,bookingStoreInsert($newerBooking),'Newest-order test insert failed.');
$newestFirst=bookingStoreAll(['all'=>true,'newestFirst'=>true]);
assertSameValue('NEW456',$newestFirst[0]['code']??null,'All bookings are not ordered newest first.');
assertSameValue(true,bookingStoreDelete('newer-id'),'Newest-order test cleanup failed.');
assertSameValue(true,bookingStoreCodeExists('ABC123'),'Code lookup failed.');
assertSameValue('Test Guest',bookingStoreFindById('test-id')['name']??null,'ID lookup failed.');
assertSameValue(1,count(bookingStoreAll(['search'=>'5550100'])),'Phone search failed.');
assertSameValue(1,bookingStoreStats()['active'],'Active count failed.');
$bounds=bookingStoreDateBounds();
assertSameValue(1,$bounds['total'],'Booking date bounds total is incorrect.');
assertSameValue($booking['date'],$bounds['minDate'],'Booking minimum date is incorrect.');
assertSameValue($booking['date'],$bounds['maxDate'],'Booking maximum date is incorrect.');
$result=bookingStoreMutateById('test-id',function(array $item): array {$item['status']='completed';$item['updatedAt']=date(DATE_ATOM);return$item;});
assertSameValue(true,$result['changed'],'Mutation failed.');
assertSameValue(null,bookingStoreFindByCode('ABC123',true),'Completed booking remained customer-visible.');
assertSameValue(0,bookingStoreStats()['active'],'Completed booking remained active.');
$preview=bookingStoreBulkDeletePreview($booking['date'],$booking['date'],['completed','cancelled']);
assertSameValue(1,$preview['total'],'Bulk delete preview total is incorrect.');
assertSameValue(1,$preview['byStatus']['completed'],'Bulk delete preview status count is incorrect.');
$exportRows=iterator_to_array(bookingStoreExportRows($booking['date'],$booking['date'],['completed']));
assertSameValue(1,count($exportRows),'CSV export selection is incorrect.');
assertSameValue('ABC123',$exportRows[0]['code']??null,'CSV export returned the wrong booking.');
$mismatchBlocked=false;
try{bookingStoreBulkDelete($booking['date'],$booking['date'],['completed'],2);}catch(RuntimeException$error){$mismatchBlocked=$error->getMessage()==='BOOKING_CLEANUP_CHANGED';}
assertSameValue(true,$mismatchBlocked,'Bulk delete did not block a changed preview count.');
assertSameValue(1,bookingStoreStats()['total'],'Count mismatch removed a booking.');
assertSameValue(1,bookingStoreBulkDelete($booking['date'],$booking['date'],['completed'],1),'Bulk delete count is incorrect.');
assertSameValue(0,bookingStoreStats()['total'],'Bulk delete did not remove the booking.');
assertSameValue(24,count(bookingStoreSqlValues($booking)),'SQL value mapping is incomplete.');

echo "booking-store tests passed\n";
