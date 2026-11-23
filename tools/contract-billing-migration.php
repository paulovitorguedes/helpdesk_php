<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!in_array($argv[1]??'',['antes','preparar','depois'],true))exit(1);
require_once dirname(__DIR__).'/src/ticket_finance.php';
date_default_timezone_set('America/Sao_Paulo');
$mode=$argv[1];$evidence=$argv[2]??'';$appRoot=$argv[3]??dirname(__DIR__);
if(!is_dir($evidence))throw new RuntimeException('Pasta de evidencias obrigatoria.');
if(($argv[4]??'')==='--test'){
    if(getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
    $d=['host'=>'127.0.0.1','port'=>13308,'name'=>'material_cost_test','charset'=>'utf8mb4','user'=>'root','pass'=>''];
}else{$config=require $appRoot.'/config/config.php';$d=$config['db'];}
$pdo=new PDO('mysql:host='.$d['host'].';port='.(int)$d['port'].';dbname='.$d['name'].';charset='.$d['charset'],$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function contractMigrationFingerprint(PDO $p,bool $lock=false):array{
    $out=[];
    foreach($p->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name,$kind]){
        if($kind!=='BASE TABLE'||str_starts_with($name,'contract_billing_'))continue;$q='`'.str_replace('`','``',$name).'`';
        $columns=$p->query('SHOW COLUMNS FROM '.$q)->fetchAll(PDO::FETCH_COLUMN);
        $keys=$p->query('SHOW INDEX FROM '.$q." WHERE Key_name='PRIMARY'")->fetchAll();usort($keys,static fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index']);$order=$keys?' ORDER BY '.implode(',',array_map(static fn($k)=>'`'.$k['Column_name'].'`',$keys)):'';
        $s=$p->query('SELECT * FROM '.$q.$order.($lock?' FOR UPDATE':''));$h=hash_init('sha256');$count=0;while($row=$s->fetch()){hash_update($h,serialize($row)."\n");$count++;}
        $out[$name]=['rows'=>$count,'columns'=>$columns,'sha256'=>hash_final($h),'schema_sha256'=>hash('sha256',$p->query('SHOW CREATE TABLE '.$q)->fetch(PDO::FETCH_NUM)[1])];
    }
    ksort($out);if(count($out)!==28)throw new RuntimeException('Inventario original divergiu das 28 tabelas.');return $out;
}
$owned=finance_gate_enter($pdo);$baseline=$evidence.'/baseline-dados.json';
try{
    if($mode==='antes'){
        if(file_exists($baseline)||$pdo->query("SHOW TABLES LIKE 'contract_billing_states'")->fetchColumn())throw new RuntimeException('Baseline/migracao ja existe; revisar.');
        $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();$before=contractMigrationFingerprint($pdo);$pdo->commit();file_put_contents($baseline,json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Baseline de 28 tabelas salvo.\n";
    }else{
        $before=json_decode(file_get_contents($baseline),true,512,JSON_THROW_ON_ERROR);if(contractMigrationFingerprint($pdo)!==$before)throw new RuntimeException('Registros ou schema original mudaram; revisar.');
        if($mode==='preparar'){
            if($pdo->query("SHOW TABLES LIKE 'contract_billing_states'")->fetchColumn())throw new RuntimeException('Migracao ja existe; nao repetir.');
            $pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/20261119_contract_billing.sql'));
            $pdo->beginTransaction();
            try{
                // Follow existing purchase/payment lock order before taking the verification snapshot.
                foreach(['materials','payables','users','clients','tickets'] as $table)$pdo->query('SELECT id FROM '.$table.' ORDER BY id FOR UPDATE')->fetchAll();
                if(contractMigrationFingerprint($pdo,true)!==$before)throw new RuntimeException('Dados originais mudaram; ativacao recusada.');
                $statement=$pdo->prepare('INSERT INTO contract_billing_states(client_id,first_competence,last_competence,last_monthly_fee,observed_month,observed_at_utc) SELECT id,NULL,NULL,0,?,UTC_TIMESTAMP() FROM clients');$statement->execute([ticket_financial_today()->format('Y-m')]);
                $pdo->exec('INSERT INTO contract_billing_accounts(receivable_id,has_contract,monthly_fee,extra_visit_fee,observed_at_utc) SELECT r.id,c.has_contract,r.monthly_fee,c.extra_visit_fee,UTC_TIMESTAMP() FROM receivables r JOIN clients c ON c.id=r.client_id');
                foreach($pdo->query('SELECT * FROM receivables ORDER BY id')->fetchAll() as $account){$prices=finance_visit_prices($pdo,$account);if($account['closed_at']===null&&$account['competence']>=ticket_financial_today()->format('Y-m')&&!finance_is_settled($account)){$protected=[];foreach($prices as $ticket=>$price)if(finance_ticket_locked($pdo,$ticket))$protected[$ticket]=$price;$prices=$protected;}contract_preserve_settled_visits($pdo,$account,$prices);}
                if((int)$pdo->query('SELECT COUNT(*) FROM contract_billing_states')->fetchColumn()!==(int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn()||(int)$pdo->query('SELECT COUNT(*) FROM contract_billing_accounts')->fetchColumn()!==(int)$pdo->query('SELECT COUNT(*) FROM receivables')->fetchColumn()||(int)$pdo->query('SELECT COUNT(*) FROM contract_billing_events')->fetchColumn())throw new RuntimeException('Referencias contratuais iniciais nao conferidas.');
                if(file_exists($evidence.'/activation-ready')||file_exists($evidence.'/activate'))throw new RuntimeException('Sinal preexistente.');
                file_put_contents($evidence.'/activation-ready','ready');$deadline=microtime(true)+45;
                while(!file_exists($evidence.'/activate')){if(microtime(true)>$deadline)throw new RuntimeException('Codigo nao sinalizou ativacao a tempo.');usleep(100000);}
                $pdo->commit();file_put_contents($evidence.'/activation-committed','committed');echo "Vigencia e protecao contratual ativadas apos instalacao do codigo.\n";
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        }
        if(contractMigrationFingerprint($pdo)!==$before)throw new RuntimeException('Conferencia final de registros/schema divergiu.');
        $counts=[];foreach(['contract_billing_states','contract_billing_accounts','contract_billing_visit_prices','contract_billing_events'] as $t)$counts[$t]=(int)$pdo->query('SELECT COUNT(*) FROM '.$t)->fetchColumn();
        file_put_contents($evidence.'/preservacao-dados.json',json_encode(['original_tables'=>28,'all_original_rows_columns_and_schema_unchanged'=>true,'new_table_counts'=>$counts,'legacy_contract_start_dates_invented'=>false,'baseline_is_observed_configuration_not_original_signing_date'=>true],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Conservacao das 28 tabelas originais confirmada.\n";
    }
}finally{finance_gate_leave($pdo,$owned);}
