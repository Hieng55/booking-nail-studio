<?php
declare(strict_types=1);

$dataDir=(string)getenv('NAIL_TEST_DATA_DIR');
if($dataDir===''||!is_dir($dataDir))throw new RuntimeException('Missing test data directory.');
define('DATA_DIR',$dataDir);
define('BOOKINGS_FILE',DATA_DIR.'/bookings.json');
define('BOOKINGS_VERSION_FILE',DATA_DIR.'/bookings.version');
$config=['booking_storage'=>'mysql','database'=>['host'=>(string)getenv('NAIL_TEST_DB_HOST'),'port'=>(int)getenv('NAIL_TEST_DB_PORT'),'name'=>(string)getenv('NAIL_TEST_DB_NAME'),'user'=>(string)getenv('NAIL_TEST_DB_USER'),'password'=>(string)getenv('NAIL_TEST_DB_PASSWORD'),'charset'=>'utf8mb4'],'database_soft_limit_mb'=>1600];

function readJson(string $file): array {$decoded=json_decode((string)@file_get_contents($file),true);return is_array($decoded)?$decoded:[];}
function writeJson(string $file,array $data): bool{return file_put_contents($file,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES))!==false;}
function mutateJson(string $file,callable $mutator,bool $backup=false): bool{$handle=fopen($file,'c+');if(!$handle||!flock($handle,LOCK_EX))return false;rewind($handle);$data=json_decode((string)stream_get_contents($handle),true);$updated=$mutator(is_array($data)?$data:[]);ftruncate($handle,0);rewind($handle);$ok=fwrite($handle,json_encode($updated,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES))!==false;fflush($handle);flock($handle,LOCK_UN);fclose($handle);return$ok;}
function normalizePhone(string $value): string{return preg_replace('/\D/','',$value)??'';}
function customerCanViewBooking(array $booking): bool{return in_array((string)($booking['status']??'pending'),['pending','confirmed'],true);}

require dirname(__DIR__).'/booking-store.php';
$mode=$argv[1]??'';$index=(int)($argv[2]??0);$barrier=$argv[3]??'';
$deadline=microtime(true)+15;while($barrier!==''&&!is_file($barrier)){if(microtime(true)>$deadline)throw new RuntimeException('Barrier timeout.');usleep(10000);}

if($mode==='initialize'){bookingStoreInitialize();echo "initialized\n";exit;}
if($mode==='insert'){
    bookingStoreInitialize();$now=date(DATE_ATOM);$booking=['id'=>sprintf('worker-%05d',$index),'code'=>sprintf('T%05d',$index),'createdAt'=>$now,'updatedAt'=>$now,'name'=>'Concurrent Guest '.$index,'phone'=>sprintf('(401) 555-%04d',$index),'email'=>'','note'=>'','date'=>date('Y-m-d',strtotime('+7 days')),'time'=>'10:00','originalDate'=>date('Y-m-d',strtotime('+7 days')),'originalTime'=>'10:00','services'=>[['id'=>'test','name'=>'Test service','price'=>25,'priceLabel'=>'$25+']],'originalServices'=>[['id'=>'test','name'=>'Test service','price'=>25,'priceLabel'=>'$25+']],'customerEditCount'=>0,'changeHistory'=>[],'total'=>25,'finalTotal'=>null,'pricingStatus'=>'estimated','status'=>'pending','manageTokenHash'=>hash('sha256','token-'.$index),'manageTokenHashes'=>[hash('sha256','token-'.$index)]];
    if(!bookingStoreInsert($booking))throw new RuntimeException('Concurrent insert failed for '.$index);echo "inserted\n";exit;
}
if($mode==='increment'){
    bookingStoreInitialize();$result=bookingStoreMutateById('legacy-1',function(array $booking): array{$booking['customerEditCount']=(int)($booking['customerEditCount']??0)+1;$booking['updatedAt']=date(DATE_ATOM);return$booking;});if(!$result['changed'])throw new RuntimeException('Concurrent increment failed.');echo "incremented\n";exit;
}
throw new RuntimeException('Unknown worker mode.');
