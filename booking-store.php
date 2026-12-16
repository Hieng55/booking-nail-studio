<?php
declare(strict_types=1);

/**
 * Booking persistence for JSON (legacy/default) and MySQL/MariaDB.
 * MySQL mode is enabled explicitly with `booking_storage => mysql` in config.php.
 */

function bookingStoreMode(): string
{
    global $config;
    return strtolower((string)($config['booking_storage'] ?? 'json')) === 'mysql' ? 'mysql' : 'json';
}

function bookingStoreIsMysql(): bool
{
    return bookingStoreMode() === 'mysql';
}

function bookingStoreJson(array $value): string
{
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) throw new RuntimeException('Unable to encode booking data.');
    return $encoded;
}

function bookingStoreDecoded($value): array
{
    $decoded = json_decode((string)($value ?? '[]'), true);
    return is_array($decoded) ? $decoded : [];
}

function bookingStoreSqlDateTime($value): string
{
    try { return (new DateTime((string)$value))->format('Y-m-d H:i:s'); }
    catch (Throwable $error) { return date('Y-m-d H:i:s'); }
}

function bookingStorePdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    global $config;
    $database = is_array($config['database'] ?? null) ? $config['database'] : [];
    $host = trim((string)($database['host'] ?? 'localhost'));
    $port = max(1, (int)($database['port'] ?? 3306));
    $name = trim((string)($database['name'] ?? ''));
    $user = trim((string)($database['user'] ?? ''));
    $password = (string)($database['password'] ?? '');
    $charset = preg_match('/^[a-zA-Z0-9_]+$/', (string)($database['charset'] ?? 'utf8mb4')) ? (string)($database['charset'] ?? 'utf8mb4') : 'utf8mb4';
    if ($name === '' || $user === '') throw new RuntimeException('MySQL booking storage is enabled but database credentials are incomplete.');
    if (!extension_loaded('pdo_mysql')) throw new RuntimeException('The pdo_mysql PHP extension is required.');

    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_PERSISTENT=>false];
    for($attempt=0;$attempt<6;$attempt++){
        try{$pdo=new PDO("mysql:host={$host};port={$port};dbname={$name};charset={$charset}",$user,$password,$options);break;}
        catch(PDOException$error){$driverCode=(int)($error->errorInfo[1]??0);if(!in_array($driverCode,[1040,1203,1226],true)||$attempt===5)throw$error;usleep(50000*($attempt+1)+random_int(0,25000));}
    }
    if(!$pdo instanceof PDO)throw new RuntimeException('Unable to connect to the booking database.');
    $schemaMarker = DATA_DIR . '/mysql-schema.ready';
    $schemaKey = hash('sha256', implode('|', [$host,$port,$name,$user,'schema-v1']));
    if (!is_file($schemaMarker) || !hash_equals($schemaKey, trim((string)file_get_contents($schemaMarker)))) {
        bookingStoreEnsureSchema($pdo);
        bookingStoreImportJsonOnce($pdo);
        @file_put_contents($schemaMarker, $schemaKey, LOCK_EX);
    }
    return $pdo;
}

function bookingStoreEnsureSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS nail_bookings (
        id VARCHAR(40) NOT NULL,
        code VARCHAR(20) NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        name VARCHAR(80) NOT NULL,
        phone VARCHAR(30) NOT NULL,
        phone_normalized VARCHAR(30) NOT NULL,
        email VARCHAR(120) NOT NULL DEFAULT '',
        note TEXT NOT NULL,
        appointment_date DATE NOT NULL,
        appointment_time TIME NOT NULL,
        original_date DATE NULL,
        original_time TIME NULL,
        services_json LONGTEXT NOT NULL,
        original_services_json LONGTEXT NOT NULL,
        customer_edit_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
        change_history_json LONGTEXT NOT NULL,
        total DECIMAL(12,2) NULL,
        final_total DECIMAL(12,2) NULL,
        pricing_status VARCHAR(20) NOT NULL DEFAULT 'estimated',
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        manage_token_hash VARCHAR(64) NOT NULL DEFAULT '',
        manage_token_hashes_json LONGTEXT NOT NULL,
        change_request_json LONGTEXT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_nail_bookings_code (code),
        KEY idx_nail_bookings_phone (phone_normalized),
        KEY idx_nail_bookings_date (appointment_date, appointment_time),
        KEY idx_nail_bookings_status_date (status, appointment_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS nail_booking_meta (
        meta_key VARCHAR(64) NOT NULL,
        meta_value VARCHAR(255) NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (meta_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $statement = $pdo->prepare("INSERT IGNORE INTO nail_booking_meta (meta_key, meta_value, updated_at) VALUES ('booking_version', '1', NOW())");
    $statement->execute();
}

function bookingStoreMeta(PDO $pdo, string $key): ?string
{
    $statement = $pdo->prepare('SELECT meta_value FROM nail_booking_meta WHERE meta_key = ?');
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
}

function bookingStoreSetMeta(PDO $pdo, string $key, string $value): void
{
    $statement = $pdo->prepare('INSERT INTO nail_booking_meta (meta_key, meta_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = NOW()');
    $statement->execute([$key, $value]);
}

function bookingStoreTouchVersion(PDO $pdo): void
{
    $pdo->exec("UPDATE nail_booking_meta SET meta_value = CAST(meta_value AS UNSIGNED) + 1, updated_at = NOW() WHERE meta_key = 'booking_version'");
}

function bookingStoreImportJsonOnce(PDO $pdo): void
{
    if (bookingStoreMeta($pdo, 'json_import_completed') !== null) return;
    $lockStatement=$pdo->query("SELECT GET_LOCK('nail_booking_json_import',30)");
    if((int)$lockStatement->fetchColumn()!==1)throw new RuntimeException('Unable to acquire the booking migration lock.');
    $legacyHandle=null;
    try {
        if(bookingStoreMeta($pdo,'json_import_completed')!==null)return;
        $existing=(int)$pdo->query('SELECT COUNT(*) FROM nail_bookings')->fetchColumn();
        if($existing>0){bookingStoreSetMeta($pdo,'json_import_completed','existing-database');return;}
        $legacy=[];$legacyRaw='';if(is_file(BOOKINGS_FILE)){$legacyHandle=fopen(BOOKINGS_FILE,'rb');if(!$legacyHandle||!flock($legacyHandle,LOCK_EX))throw new RuntimeException('Unable to lock the legacy booking file.');$legacyRaw=(string)stream_get_contents($legacyHandle);$decoded=json_decode($legacyRaw?:'[]',true);if(!is_array($decoded))throw new RuntimeException('The legacy booking file is not valid JSON.');$legacy=$decoded;}
        if($legacy&&is_file(BOOKINGS_FILE)){$backup=DATA_DIR.'/bookings.pre-mysql.json';if(!is_file($backup)&&file_put_contents($backup,$legacyRaw,LOCK_EX)===false)throw new RuntimeException('Unable to create the pre-MySQL booking backup.');}
        $pdo->beginTransaction();
        try{foreach($legacy as $booking)bookingStoreInsertSql($pdo,$booking);bookingStoreSetMeta($pdo,'json_import_completed',date(DATE_ATOM));bookingStoreSetMeta($pdo,'json_import_count',(string)count($legacy));bookingStoreTouchVersion($pdo);$pdo->commit();}
        catch(Throwable$error){if($pdo->inTransaction())$pdo->rollBack();throw$error;}
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    } finally {
        if(is_resource($legacyHandle)){flock($legacyHandle,LOCK_UN);fclose($legacyHandle);}
        $pdo->query("SELECT RELEASE_LOCK('nail_booking_json_import')");
    }
}

function bookingStoreRow(array $row): array
{
    $booking = [
        'id'=>(string)$row['id'], 'code'=>(string)$row['code'],
        'createdAt'=>(new DateTime((string)$row['created_at']))->format(DATE_ATOM),
        'updatedAt'=>(new DateTime((string)$row['updated_at']))->format(DATE_ATOM),
        'name'=>(string)$row['name'], 'phone'=>(string)$row['phone'], 'email'=>(string)$row['email'], 'note'=>(string)$row['note'],
        'date'=>(string)$row['appointment_date'], 'time'=>substr((string)$row['appointment_time'],0,5),
        'originalDate'=>$row['original_date']!==null?(string)$row['original_date']:'',
        'originalTime'=>$row['original_time']!==null?substr((string)$row['original_time'],0,5):'',
        'services'=>bookingStoreDecoded($row['services_json']), 'originalServices'=>bookingStoreDecoded($row['original_services_json']),
        'customerEditCount'=>(int)$row['customer_edit_count'], 'changeHistory'=>bookingStoreDecoded($row['change_history_json']),
        'total'=>$row['total']===null?null:(float)$row['total'], 'finalTotal'=>$row['final_total']===null?null:(float)$row['final_total'],
        'pricingStatus'=>(string)$row['pricing_status'], 'status'=>(string)$row['status'],
        'manageTokenHash'=>(string)$row['manage_token_hash'], 'manageTokenHashes'=>bookingStoreDecoded($row['manage_token_hashes_json']),
    ];
    if ($row['change_request_json'] !== null && $row['change_request_json'] !== '') $booking['changeRequest'] = bookingStoreDecoded($row['change_request_json']);
    return $booking;
}

function bookingStoreSqlValues(array $booking): array
{
    return [
        (string)($booking['id']??''), (string)($booking['code']??''),
        bookingStoreSqlDateTime($booking['createdAt']??'now'), bookingStoreSqlDateTime($booking['updatedAt']??$booking['createdAt']??'now'),
        (string)($booking['name']??''), (string)($booking['phone']??''), normalizePhone((string)($booking['phone']??'')),
        (string)($booking['email']??''), (string)($booking['note']??''), (string)($booking['date']??''), (string)($booking['time']??''),
        ($booking['originalDate']??'')!==''?(string)$booking['originalDate']:null, ($booking['originalTime']??'')!==''?(string)$booking['originalTime']:null,
        bookingStoreJson(is_array($booking['services']??null)?$booking['services']:[]), bookingStoreJson(is_array($booking['originalServices']??null)?$booking['originalServices']:[]),
        max(0,(int)($booking['customerEditCount']??0)), bookingStoreJson(is_array($booking['changeHistory']??null)?$booking['changeHistory']:[]),
        $booking['total']??null, $booking['finalTotal']??null, (string)($booking['pricingStatus']??'estimated'), (string)($booking['status']??'pending'),
        (string)($booking['manageTokenHash']??''), bookingStoreJson(is_array($booking['manageTokenHashes']??null)?$booking['manageTokenHashes']:[]),
        isset($booking['changeRequest'])&&is_array($booking['changeRequest'])?bookingStoreJson($booking['changeRequest']):null,
    ];
}

function bookingStoreInsertSql(PDO $pdo, array $booking): void
{
    $sql = 'INSERT INTO nail_bookings (id,code,created_at,updated_at,name,phone,phone_normalized,email,note,appointment_date,appointment_time,original_date,original_time,services_json,original_services_json,customer_edit_count,change_history_json,total,final_total,pricing_status,status,manage_token_hash,manage_token_hashes_json,change_request_json) VALUES (' . implode(',', array_fill(0,24,'?')) . ')';
    $pdo->prepare($sql)->execute(bookingStoreSqlValues($booking));
}

function bookingStoreUpdateSql(PDO $pdo, array $booking): void
{
    $values = bookingStoreSqlValues($booking);
    $id = array_shift($values);
    array_shift($values); // code is immutable after creation
    $columns = ['created_at','updated_at','name','phone','phone_normalized','email','note','appointment_date','appointment_time','original_date','original_time','services_json','original_services_json','customer_edit_count','change_history_json','total','final_total','pricing_status','status','manage_token_hash','manage_token_hashes_json','change_request_json'];
    $assignments = implode(',', array_map(fn($column)=>"{$column}=?",$columns));
    $values[] = $id;
    $pdo->prepare("UPDATE nail_bookings SET {$assignments} WHERE id=?")->execute($values);
}

function bookingStoreInitialize(): void
{
    if (bookingStoreIsMysql()) { bookingStorePdo(); return; }
    if (!file_exists(BOOKINGS_FILE)) writeJson(BOOKINGS_FILE, []);
}

function bookingStoreAll(array $filters = []): array
{
    if (!bookingStoreIsMysql()) {
        $items = readJson(BOOKINGS_FILE);
        if (($filters['search']??'') !== '') {
            $search=(string)$filters['search'];$codeSearch=strtoupper(ltrim($search,"# \t\n\r\0\x0B"));$phoneSearch=normalizePhone($search);
            $items=array_values(array_filter($items,fn($b)=>(($codeSearch!==''&&strpos(strtoupper((string)($b['code']??'')),$codeSearch)!==false)||($phoneSearch!==''&&strpos(normalizePhone((string)($b['phone']??'')),$phoneSearch)!==false))));
            usort($items,fn($a,$b)=>(strtotime((string)($b['createdAt']??''))?:0)<=>(strtotime((string)($a['createdAt']??''))?:0));return$items;
        }
        if(!empty($filters['all'])){usort($items,fn($a,$b)=>(strtotime((string)($b['createdAt']??''))?:0)<=>(strtotime((string)($a['createdAt']??''))?:0));return$items;}
        if (($filters['from']??'')!==''&&($filters['to']??'')!=='') return array_values(array_filter($items,fn($b)=>($b['date']??'')>=$filters['from']&&($b['date']??'')<=$filters['to']));
        if (($filters['month']??'')!=='') return array_values(array_filter($items,fn($b)=>strpos((string)($b['date']??''),$filters['month'].'-')===0));
        if (($filters['date']??'')!=='') return array_values(array_filter($items,fn($b)=>($b['date']??'')===$filters['date']));
        return $items;
    }

    $pdo=bookingStorePdo();$where=[];$params=[];
    if (($filters['search']??'')!=='') {
        $search=(string)$filters['search'];$code=preg_replace('/[^A-Z0-9]/','',strtoupper($search))??'';$phone=normalizePhone($search);$parts=[];
        if($code!==''){$parts[]='code LIKE ?';$params[]='%'.$code.'%';}if($phone!==''){$parts[]='phone_normalized LIKE ?';$params[]='%'.$phone.'%';}if(!$parts)return[];$where[]='('.implode(' OR ',$parts).')';
    } elseif (($filters['from']??'')!==''&&($filters['to']??'')!=='') {$where[]='appointment_date BETWEEN ? AND ?';$params[]=$filters['from'];$params[]=$filters['to'];}
    elseif (($filters['month']??'')!=='') {$where[]='appointment_date BETWEEN ? AND ?';$params[]=$filters['month'].'-01';$params[]=date('Y-m-t',strtotime($filters['month'].'-01'));}
    elseif (($filters['date']??'')!=='') {$where[]='appointment_date=?';$params[]=$filters['date'];}
    $order=!empty($filters['newestFirst'])?'created_at DESC':'appointment_date, appointment_time';$sql='SELECT * FROM nail_bookings'.($where?' WHERE '.implode(' AND ',$where):'')." ORDER BY {$order}";
    $statement=$pdo->prepare($sql);$statement->execute($params);return array_map('bookingStoreRow',$statement->fetchAll());
}

function bookingStoreFindById(string $id): ?array
{
    if (!bookingStoreIsMysql()) { foreach(readJson(BOOKINGS_FILE) as $booking)if((string)($booking['id']??'')===$id)return$booking;return null; }
    $statement=bookingStorePdo()->prepare('SELECT * FROM nail_bookings WHERE id=? LIMIT 1');$statement->execute([$id]);$row=$statement->fetch();return$row?bookingStoreRow($row):null;
}

function bookingStoreFindByCode(string $code, bool $customerVisible = false): ?array
{
    if (!bookingStoreIsMysql()) { foreach(readJson(BOOKINGS_FILE) as $booking)if(hash_equals((string)($booking['code']??''),$code)&&(!$customerVisible||customerCanViewBooking($booking)))return$booking;return null; }
    $sql='SELECT * FROM nail_bookings WHERE code=?'.($customerVisible?" AND status IN ('pending','confirmed')":'').' LIMIT 1';$statement=bookingStorePdo()->prepare($sql);$statement->execute([$code]);$row=$statement->fetch();return$row?bookingStoreRow($row):null;
}

function bookingStoreCodeExists(string $code): bool
{
    return bookingStoreFindByCode($code,false)!==null;
}

function bookingStoreInsert(array $booking): bool
{
    if (!bookingStoreIsMysql()) return mutateJson(BOOKINGS_FILE,function($items)use($booking){$items[]=$booking;return$items;},true);
    $pdo=bookingStorePdo();try{$pdo->beginTransaction();bookingStoreInsertSql($pdo,$booking);bookingStoreTouchVersion($pdo);$pdo->commit();return true;}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();if($error instanceof PDOException&&$error->getCode()==='23000')return false;throw$error;}
}

function bookingStoreMutateById(string $id, callable $mutator): array
{
    if (!bookingStoreIsMysql()) {
        $found=false;$updated=null;$changed=false;$ok=mutateJson(BOOKINGS_FILE,function($items)use($id,$mutator,&$found,&$updated,&$changed){foreach($items as &$item)if((string)($item['id']??'')===$id){$found=true;$result=$mutator($item);if(is_array($result)){$item=$result;$updated=$item;$changed=true;}else$updated=$item;break;}return$items;},true);
        return['ok'=>$ok,'found'=>$found,'booking'=>$updated,'changed'=>$changed];
    }
    $pdo=bookingStorePdo();$pdo->beginTransaction();try{$statement=$pdo->prepare('SELECT * FROM nail_bookings WHERE id=? FOR UPDATE');$statement->execute([$id]);$row=$statement->fetch();if(!$row){$pdo->commit();return['ok'=>true,'found'=>false,'booking'=>null,'changed'=>false];}$booking=bookingStoreRow($row);$result=$mutator($booking);$changed=is_array($result);$updated=$changed?$result:$booking;if($changed){bookingStoreUpdateSql($pdo,$updated);bookingStoreTouchVersion($pdo);}$pdo->commit();return['ok'=>true,'found'=>true,'booking'=>$updated,'changed'=>$changed];}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw$error;}
}

function bookingStoreDelete(string $id): bool
{
    if (!bookingStoreIsMysql()) return mutateJson(BOOKINGS_FILE,fn($items)=>array_values(array_filter($items,fn($booking)=>(string)($booking['id']??'')!==$id)),true);
    $pdo=bookingStorePdo();$pdo->beginTransaction();try{$statement=$pdo->prepare('DELETE FROM nail_bookings WHERE id=?');$statement->execute([$id]);if($statement->rowCount()>0)bookingStoreTouchVersion($pdo);$pdo->commit();return true;}catch(Throwable$error){if($pdo->inTransaction())$pdo->rollBack();throw$error;}
}

function bookingStoreBulkDeletePreview(string $from, string $to, array $statuses): array
{
    $counts=['pending'=>0,'confirmed'=>0,'completed'=>0,'cancelled'=>0];
    if(!bookingStoreIsMysql()){
        foreach(readJson(BOOKINGS_FILE)as$booking){$date=(string)($booking['date']??'');$status=(string)($booking['status']??'pending');if($date>=$from&&$date<=$to&&in_array($status,$statuses,true))$counts[$status]=($counts[$status]??0)+1;}
    }else{
        $placeholders=implode(',',array_fill(0,count($statuses),'?'));$statement=bookingStorePdo()->prepare("SELECT status,COUNT(*) total FROM nail_bookings WHERE appointment_date BETWEEN ? AND ? AND status IN ({$placeholders}) GROUP BY status");$statement->execute(array_merge([$from,$to],$statuses));foreach($statement->fetchAll()as$row)$counts[(string)$row['status']]=(int)$row['total'];
    }
    return['total'=>array_sum($counts),'byStatus'=>$counts,'from'=>$from,'to'=>$to,'statuses'=>array_values($statuses)];
}

function bookingStoreDateBounds(): array
{
    if(!bookingStoreIsMysql()){$dates=[];foreach(readJson(BOOKINGS_FILE)as$booking){$date=(string)($booking['date']??'');if($date!=='')$dates[]=$date;}sort($dates);return['total'=>count($dates),'minDate'=>$dates[0]??null,'maxDate'=>$dates?end($dates):null];}
    $row=bookingStorePdo()->query('SELECT COUNT(*) total, MIN(appointment_date) min_date, MAX(appointment_date) max_date FROM nail_bookings')->fetch();return['total'=>(int)($row['total']??0),'minDate'=>$row['min_date']!==null?(string)$row['min_date']:null,'maxDate'=>$row['max_date']!==null?(string)$row['max_date']:null];
}

function bookingStoreExportRows(string $from, string $to, array $statuses): iterable
{
    if(!bookingStoreIsMysql()){
        foreach(readJson(BOOKINGS_FILE)as$booking){$date=(string)($booking['date']??'');$status=(string)($booking['status']??'pending');if($date>=$from&&$date<=$to&&in_array($status,$statuses,true))yield$booking;}
        return;
    }
    $placeholders=implode(',',array_fill(0,count($statuses),'?'));$statement=bookingStorePdo()->prepare("SELECT * FROM nail_bookings WHERE appointment_date BETWEEN ? AND ? AND status IN ({$placeholders}) ORDER BY appointment_date,appointment_time");$statement->execute(array_merge([$from,$to],$statuses));while($row=$statement->fetch())yield bookingStoreRow($row);
}

function bookingStoreBulkDelete(string $from, string $to, array $statuses, int $expectedCount): int
{
    if(!bookingStoreIsMysql()){$deleted=0;$ok=mutateJson(BOOKINGS_FILE,function($items)use($from,$to,$statuses,$expectedCount,&$deleted){$matching=[];foreach($items as$index=>$booking){$date=(string)($booking['date']??'');$status=(string)($booking['status']??'pending');if($date>=$from&&$date<=$to&&in_array($status,$statuses,true))$matching[]=$index;}if(count($matching)!==$expectedCount)throw new RuntimeException('BOOKING_CLEANUP_CHANGED');$remove=array_flip($matching);$deleted=count($matching);return array_values(array_filter($items,fn($_,$index)=>!isset($remove[$index]),ARRAY_FILTER_USE_BOTH));},true);if(!$ok)throw new RuntimeException('Unable to delete booking records.');return$deleted;}
    $pdo=bookingStorePdo();$pdo->beginTransaction();try{$placeholders=implode(',',array_fill(0,count($statuses),'?'));$params=array_merge([$from,$to],$statuses);$where="appointment_date BETWEEN ? AND ? AND status IN ({$placeholders})";$select=$pdo->prepare("SELECT id FROM nail_bookings WHERE {$where} FOR UPDATE");$select->execute($params);$ids=$select->fetchAll(PDO::FETCH_COLUMN);if(count($ids)!==$expectedCount)throw new RuntimeException('BOOKING_CLEANUP_CHANGED');if(!$ids){$pdo->commit();return 0;}$deleted=0;foreach(array_chunk($ids,500)as$chunk){$idPlaceholders=implode(',',array_fill(0,count($chunk),'?'));$statement=$pdo->prepare("DELETE FROM nail_bookings WHERE id IN ({$idPlaceholders})");$statement->execute($chunk);$deleted+=$statement->rowCount();}if($deleted!==$expectedCount)throw new RuntimeException('BOOKING_CLEANUP_CHANGED');bookingStoreTouchVersion($pdo);$pdo->commit();return$deleted;}catch(Throwable$error){if($pdo->inTransaction())$pdo->rollBack();throw$error;}
}

function bookingStoreCustomerMatches(string $lookupCode, string $digits, bool $isPhone, string $today): array
{
    if (!bookingStoreIsMysql()) {
        $matches=[];foreach(readJson(BOOKINGS_FILE)as$booking){$match=$isPhone?hash_equals(normalizePhone((string)($booking['phone']??'')),$digits):hash_equals(strtoupper((string)($booking['code']??'')),$lookupCode);if(!$match||!customerCanViewBooking($booking))continue;if($isPhone&&($booking['date']??'')<$today)continue;$matches[]=$booking;if(!$isPhone)break;}usort($matches,fn($a,$b)=>(($a['date']??'')<=>($b['date']??''))?:(($a['time']??'')<=>($b['time']??'')));return array_slice($matches,0,5);
    }
    $pdo=bookingStorePdo();if($isPhone){$statement=$pdo->prepare("SELECT * FROM nail_bookings WHERE phone_normalized=? AND appointment_date>=? AND status IN ('pending','confirmed') ORDER BY appointment_date,appointment_time LIMIT 5");$statement->execute([$digits,$today]);}else{$statement=$pdo->prepare("SELECT * FROM nail_bookings WHERE code=? AND status IN ('pending','confirmed') LIMIT 1");$statement->execute([$lookupCode]);}return array_map('bookingStoreRow',$statement->fetchAll());
}

function bookingStoreActiveOnDate(string $date): int
{
    if (!bookingStoreIsMysql()) return count(array_filter(readJson(BOOKINGS_FILE),fn($booking)=>($booking['date']??'')===$date&&!in_array((string)($booking['status']??''),['cancelled','completed'],true)));
    $statement=bookingStorePdo()->prepare("SELECT COUNT(*) FROM nail_bookings WHERE appointment_date=? AND status NOT IN ('cancelled','completed')");$statement->execute([$date]);return(int)$statement->fetchColumn();
}

function bookingStoreStats(): array
{
    if (!bookingStoreIsMysql()) {$items=readJson(BOOKINGS_FILE);return['total'=>count($items),'active'=>count(array_filter($items,fn($booking)=>in_array((string)($booking['status']??''),['pending','confirmed'],true)))];}
    $row=bookingStorePdo()->query("SELECT COUNT(*) total, SUM(CASE WHEN status IN ('pending','confirmed') THEN 1 ELSE 0 END) active FROM nail_bookings")->fetch();return['total'=>(int)$row['total'],'active'=>(int)$row['active']];
}

function bookingStoreVersion(): string
{
    if (!bookingStoreIsMysql()) {if(is_file(BOOKINGS_VERSION_FILE))return trim((string)file_get_contents(BOOKINGS_VERSION_FILE));clearstatcache(true,BOOKINGS_FILE);$stat=@stat(BOOKINGS_FILE);return$stat?implode('-',[(string)$stat['mtime'],(string)$stat['ctime'],(string)$stat['size']]):'0';}
    return bookingStoreMeta(bookingStorePdo(),'booking_version')??'0';
}

function bookingStoreHealth(array $config): array
{
    if (!bookingStoreIsMysql()) {$limitMb=max(1,min(1024,(int)($config['booking_json_soft_limit_mb']??20)));clearstatcache(true,BOOKINGS_FILE);$bytes=is_file(BOOKINGS_FILE)?max(0,(int)filesize(BOOKINGS_FILE)):0;$limitBytes=$limitMb*1024*1024;$percent=$limitBytes>0?round($bytes/$limitBytes*100,2):0;return['mode'=>'json','bytes'=>$bytes,'limitBytes'=>$limitBytes,'limitMb'=>$limitMb,'usedPercent'=>$percent,'state'=>$percent>=90?'critical':($percent>=70?'warning':'healthy'),'warningAtPercent'=>70,'criticalAtPercent'=>90];}
    $pdo=bookingStorePdo();$statement=$pdo->query("SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('nail_bookings','nail_booking_meta')");$bytes=(int)$statement->fetchColumn();$limitMb=max(10,min(10240,(int)($config['database_soft_limit_mb']??1600)));$limitBytes=$limitMb*1024*1024;$percent=$limitBytes>0?round($bytes/$limitBytes*100,2):0;return['mode'=>'mysql','bytes'=>$bytes,'limitBytes'=>$limitBytes,'limitMb'=>$limitMb,'usedPercent'=>$percent,'state'=>$percent>=90?'critical':($percent>=70?'warning':'healthy'),'warningAtPercent'=>70,'criticalAtPercent'=>90];
}
