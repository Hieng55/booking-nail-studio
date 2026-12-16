<?php
declare(strict_types=1);

if(!extension_loaded('pdo_mysql'))throw new RuntimeException('pdo_mysql is required for this test.');
$db=['host'=>(string)(getenv('NAIL_TEST_DB_HOST')?:'127.0.0.1'),'port'=>(int)(getenv('NAIL_TEST_DB_PORT')?:33078),'name'=>(string)(getenv('NAIL_TEST_DB_NAME')?:'nail_test'),'user'=>(string)(getenv('NAIL_TEST_DB_USER')?:'nail_test_user'),'password'=>(string)(getenv('NAIL_TEST_DB_PASSWORD')?:'test-app-only')];
if(strpos($db['name'],'nail_test')!==0)throw new RuntimeException('Refusing to run against a non-test database.');
$pdo=new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4",$db['user'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP TABLE IF EXISTS nail_bookings');$pdo->exec('DROP TABLE IF EXISTS nail_booking_meta');$pdo=null;

$testDir=sys_get_temp_dir().'/nail-mysql-concurrency-'.bin2hex(random_bytes(6));mkdir($testDir,0700,true);
register_shutdown_function(function()use($testDir): void{foreach(glob($testDir.'/*')?:[]as$file)if(is_file($file))unlink($file);@rmdir($testDir);});
$legacy=[];for($index=1;$index<=9;$index++){$now=date(DATE_ATOM);$legacy[]=['id'=>'legacy-'.$index,'code'=>sprintf('L%05d',$index),'createdAt'=>$now,'updatedAt'=>$now,'name'=>'Legacy Guest '.$index,'phone'=>sprintf('(401) 444-%04d',$index),'email'=>'','note'=>'','date'=>date('Y-m-d',strtotime('+7 days')),'time'=>'10:00','originalDate'=>date('Y-m-d',strtotime('+7 days')),'originalTime'=>'10:00','services'=>[],'originalServices'=>[],'customerEditCount'=>0,'changeHistory'=>[],'total'=>null,'finalTotal'=>null,'pricingStatus'=>'contact','status'=>'pending','manageTokenHash'=>hash('sha256','legacy-'.$index),'manageTokenHashes'=>[hash('sha256','legacy-'.$index)]];}
file_put_contents($testDir.'/bookings.json',json_encode($legacy,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
putenv('NAIL_TEST_DATA_DIR='.$testDir);putenv('NAIL_TEST_DB_HOST='.$db['host']);putenv('NAIL_TEST_DB_PORT='.(string)$db['port']);putenv('NAIL_TEST_DB_NAME='.$db['name']);putenv('NAIL_TEST_DB_USER='.$db['user']);putenv('NAIL_TEST_DB_PASSWORD='.$db['password']);

function runConcurrentWorkers(string $mode,int $count,string $testDir): void{
    $barrier=$testDir.'/barrier-'.$mode;if(is_file($barrier))unlink($barrier);$processes=[];$worker=__DIR__.'/mysql-concurrency-worker.php';
    for($index=1;$index<=$count;$index++){$pipes=[];$process=proc_open([PHP_BINARY,'-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql',$worker,$mode,(string)$index,$barrier],[1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Unable to start worker.');$processes[]=[$process,$pipes,$index];}
    usleep(200000);file_put_contents($barrier,'go');$failures=[];
    foreach($processes as[$process,$pipes,$index]){$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);if($exit!==0)$failures[]="#{$index} exit {$exit}: {$stdout} {$stderr}";}
    if($failures)throw new RuntimeException($mode.' worker failures: '.implode(' | ',$failures));
}
function assertTest($condition,string $message): void{if(!$condition)throw new RuntimeException($message);}

$started=microtime(true);runConcurrentWorkers('initialize',10,$testDir);
define('DATA_DIR',$testDir);define('BOOKINGS_FILE',DATA_DIR.'/bookings.json');define('BOOKINGS_VERSION_FILE',DATA_DIR.'/bookings.version');
$config=['booking_storage'=>'mysql','database'=>['host'=>$db['host'],'port'=>$db['port'],'name'=>$db['name'],'user'=>$db['user'],'password'=>$db['password'],'charset'=>'utf8mb4'],'database_soft_limit_mb'=>1600];
function readJson(string $file): array{$decoded=json_decode((string)@file_get_contents($file),true);return is_array($decoded)?$decoded:[];}
function writeJson(string $file,array $data): bool{return file_put_contents($file,json_encode($data))!==false;}
function mutateJson(string $file,callable $mutator,bool $backup=false): bool{return false;}
function normalizePhone(string $value): string{return preg_replace('/\D/','',$value)??'';}
function customerCanViewBooking(array $booking): bool{return in_array((string)($booking['status']??'pending'),['pending','confirmed'],true);}
require dirname(__DIR__).'/booking-store.php';bookingStoreInitialize();
assertTest(bookingStoreStats()['total']===9,'Concurrent migration did not import exactly 9 records.');
assertTest(count(readJson($testDir.'/bookings.pre-mysql.json'))===9,'Pre-MySQL backup is incomplete.');

runConcurrentWorkers('insert',30,$testDir);$stats=bookingStoreStats();assertTest($stats['total']===39,'Expected 39 bookings after 30 concurrent inserts, got '.$stats['total']);
$check=bookingStorePdo()->query('SELECT COUNT(*) total,COUNT(DISTINCT code) unique_codes,COUNT(DISTINCT id) unique_ids FROM nail_bookings')->fetch();assertTest((int)$check['total']===39&&(int)$check['unique_codes']===39&&(int)$check['unique_ids']===39,'Duplicate or missing rows detected.');
assertTest(count(bookingStoreAll(['search'=>'555-0015']))===1,'Indexed phone search failed after concurrent inserts.');

runConcurrentWorkers('increment',30,$testDir);$updated=bookingStoreFindById('legacy-1');assertTest((int)$updated['customerEditCount']===30,'Lost update detected: expected 30 increments, got '.(int)$updated['customerEditCount']);
$completed=bookingStoreMutateById('worker-00001',function(array $booking): array{$booking['status']='completed';$booking['updatedAt']=date(DATE_ATOM);return$booking;});assertTest($completed['changed']===true,'Unable to complete test booking.');
assertTest(bookingStoreFindByCode('T00001',true)===null,'Completed booking remained visible to customers.');
assertTest(count(bookingStoreAll(['search'=>'T00001']))===1,'Completed booking disappeared from Admin search.');
$beforeDuplicate=bookingStoreStats()['total'];$duplicate=bookingStoreFindById('worker-00002');$duplicate['id']='duplicate-test-id';assertTest(bookingStoreInsert($duplicate)===false,'Duplicate booking code was accepted.');assertTest(bookingStoreStats()['total']===$beforeDuplicate,'Duplicate insert left a partial row.');
$elapsed=round(microtime(true)-$started,3);echo json_encode(['result'=>'passed','migrated'=>9,'concurrentInserts'=>30,'totalRows'=>39,'uniqueCodes'=>(int)$check['unique_codes'],'serializedUpdates'=>(int)$updated['customerEditCount'],'seconds'=>$elapsed],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
