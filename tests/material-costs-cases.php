<?php
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
$m=costNewMaterial(2,'100');costBuy($m,3,'180');
$purchases=$pdo->query('SELECT id FROM material_purchases WHERE material_id='.$m.' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$t=costTicket($m,3);$a=costActive($t);
costCheck(count($a)===2&&(int)$a[0]['quantity']===2&&$a[0]['unit_cost']==='50.0000'&&(int)$a[1]['quantity']===1&&$a[1]['unit_cost']==='60.0000','Duas compras no mesmo dia consomem primeiro a cadastrada primeiro, com rateio');
$before=$pdo->query('SELECT * FROM material_cost_allocations ORDER BY id')->fetchAll();costTicket($m,3,$t,['request_text'=>'Texto corrigido','materials'=>[['material_id'=>(string)$m,'quantity'=>'3','unit_price'=>'120']]]);
costCheck($pdo->query('SELECT * FROM material_cost_allocations ORDER BY id')->fetchAll()===$before,'Editar texto/preco vendido nao recalcula nem recria custo');
costTicket($m,2,$t);$a=costActive($t);$return=$pdo->query("SELECT * FROM material_cost_lots WHERE material_id=$m AND kind='devolucao' ORDER BY id DESC LIMIT 1")->fetch();
costCheck(count($a)===1&&$a[0]['unit_cost']==='50.0000'&&$return['unit_cost']==='60.0000'&&(int)$return['available_quantity']===1,'Reduzir 50+50+60 devolve a ultima unidade consumida de 60');
$t2=costTicket($m,1);costCheck(costActive($t2)[0]['unit_cost']==='60.0000','Unidade devolvida sai antes das compras nunca consumidas');
costTicket($m,2,$t,['status'=>'cancelado']);$before=costSnapshot();costTicket($m,1,$t2,['status'=>'cancelado']);
$t3=costTicket($m,1);costCheck(costActive($t3)[0]['unit_cost']==='60.0000','Retorno de 50 seguido de retorno de 60 prioriza ultima devolucao de 60');
$count=(int)$pdo->query('SELECT COUNT(*) FROM material_cost_returns')->fetchColumn();costTicket($m,1,$t2,['status'=>'cancelado']);costCheck((int)$pdo->query('SELECT COUNT(*) FROM material_cost_returns')->fetchColumn()===$count,'Repetir cancelamento nao duplica retorno nem saldo');
costTicket($m,1,$t2,['status'=>'aberto']);costCheck(count(costActive($t2))===1,'Reativar cancelado cria nova alocacao de origem');
$swap=costNewMaterial(2,'10');costTicket($swap,1,$t3);costCheck((int)$pdo->query('SELECT material_id FROM material_cost_allocations WHERE ticket_id='.$t3.' AND quantity>returned_quantity')->fetchColumn()===$swap,'Trocar material devolve origem anterior e aloca a nova');
foreach([$m,$swap] as $id){material_cost_assert_balance($pdo,$id);costCheck(true,'Saldo fisico e de origens conferem apos troca/cancelamento');}

// Legacy cannot be costed retrospectively. Confirmation is authorized but does not itself return stock.
$before=costSnapshot();costTicket(1,1,1,['status'=>'cancelado']);costCheck(costSnapshot()===$before,'Devolucao legada sem origem recusa atomicamente');
$page=costHttp('tickets.php?edit=1',null,'tecnico');costCheck(str_contains($page['body'],'confirmar em Materiais'),'Recusa de legado informa como confirmar origem');
$before=costSnapshot();$r=costConfirm(1,1,[1=>'1'],'tecnico');costCheck($r['status']===403&&costSnapshot()===$before,'Tecnico nao confirma origem nem pela URL direta');
$before=costSnapshot();costConfirm(1,1,[$purchases[0]=>'1']);costCheck(costSnapshot()===$before,'Compra de outro material e recusada sem alteracao');
$before=costSnapshot();costConfirm(1,1,[1=>'2']);costCheck(costSnapshot()===$before,'Confirmacao maior que unidades legadas da compra e recusada');
$stock=material_cost_balance($pdo,1);costConfirm(1,1,[1=>'1']);
costCheck(material_cost_balance($pdo,1)===$stock&&(int)$pdo->query('SELECT COUNT(*) FROM material_cost_allocations WHERE ticket_id=1')->fetchColumn()===0,'Confirmacao financeira nao movimenta estoque nem preenche custo da venda antiga');
costTicket(1,1,1,['status'=>'cancelado']);
costCheck(material_cost_balance($pdo,1)===2&&(int)$pdo->query('SELECT returned_quantity FROM material_cost_legacy_positions WHERE ticket_id=1')->fetchColumn()===1,'Cancelamento elegivel efetiva retorno legado na origem confirmada');
costCheck($pdo->query("SELECT unit_cost FROM material_cost_lots WHERE material_id=1 AND kind='devolucao'")->fetchColumn()==='15.0000','Retorno legado usa custo da compra confirmada');
costCheck((int)$pdo->query('SELECT COUNT(*) FROM material_cost_allocations WHERE ticket_id=1')->fetchColumn()===0,'Devolucao atual nao inventa alocacao para venda antiga');
$t=costTicket(1,1);costCheck(costActive($t)[0]['unit_cost']==='15.0000','Peca legada retornada pode sair novamente com custo confirmado');

// Purchase editing stays compatible with accounts payable and established safeguards.
$editable=costNewMaterial(2,'10');$p=material_latest_purchase($pdo,$editable);
$input=['edit_last_purchase'=>'1','csrf'=>'cost-test-csrf','id'=>(string)$editable,'description'=>'Descricao corrigida ficticia','minimum_stock'=>'0','notes'=>'','last_purchase_id'=>(string)$p['id'],'last_purchase_revision'=>material_purchase_revision($p),'last_purchase_date'=>$p['purchase_date'],'last_purchase_quantity'=>'3','last_purchase_total_cost'=>'12','last_purchase_supplier'=>'Fornecedor corrigido','last_purchase_notes'=>''];
costHttp('materials.php',$input);$p=material_latest_purchase($pdo,$editable);costCheck((int)$p['quantity']===3&&material_cost_balance($pdo,$editable)===3&&$pdo->query('SELECT unit_cost FROM material_cost_lots WHERE purchase_id='.(int)$p['id'])->fetchColumn()==='4.0000','Editar compra sem saida sincroniza saldo e custo do lote');
$sold=costTicket($editable,1);$p=material_latest_purchase($pdo,$editable);$input['last_purchase_revision']=material_purchase_revision($p);$input['last_purchase_quantity']='4';$before=costSnapshot();costHttp('materials.php',$input);costCheck(costSnapshot()===$before,'Compra com custo de saida fica protegida contra correcao de quantidade/valor');
$unsold=costNewMaterial(1,'25');costHttp('materials.php',['csrf'=>'cost-test-csrf','action'=>'delete','id'=>(string)$unsold]);
costCheck((int)$pdo->query('SELECT COUNT(*) FROM materials WHERE id='.$unsold)->fetchColumn()===0&&(int)$pdo->query('SELECT COUNT(*) FROM material_cost_lots WHERE material_id='.$unsold)->fetchColumn()===0,'Exclusao elegivel remove lotes de compra sem historico de venda');
$before=costSnapshot();costHttp('materials.php',['csrf'=>'cost-test-csrf','action'=>'delete','id'=>(string)$editable]);costCheck(costSnapshot()===$before,'Material com venda permanece protegido contra exclusao');

// Insufficient origin balance and intermediate failures must roll back every business aggregate.
$bad=costNewMaterial(1,'10');$pdo->exec('UPDATE material_cost_lots SET available_quantity=0 WHERE material_id='.$bad);$before=costSnapshot();costTicket($bad,1);costCheck(costSnapshot()===$before,'Saldo fisico sem origem disponivel recusa e desfaz chamado/estoque/financeiro');$pdo->exec('UPDATE material_cost_lots SET available_quantity=1 WHERE material_id='.$bad);
$pdo->exec("CREATE TRIGGER fail_cost_allocation BEFORE INSERT ON material_cost_allocations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Falha de custo sintetica'");$before=costSnapshot();costTicket($bad,1);costCheck(costSnapshot()===$before,'Falha ao registrar custo desfaz compra de materiais do chamado e parcelas');$pdo->exec('DROP TRIGGER fail_cost_allocation');
$precision=costNewMaterial(3,'100');$t=costTicket($precision,3);costCheck(costActive($t)[0]['unit_cost']==='33.3333'&&$pdo->query('SELECT total_cost FROM material_purchases WHERE material_id='.$precision)->fetchColumn()==='100.00','Divisao nao exata conserva quatro casas do custo e total pago original');
$zero=costNewMaterial(1,'0');$t=costTicket($zero,1);costCheck(costActive($t)[0]['unit_cost']==='0.0000','Custo zero comprovado permanece distinto de origem desconhecida');
$r=costHttp('material-cost-origins.php?material_id=1',null,'financeiro');
costCheck($r['status']===200&&str_contains($r['body'],'Histórico de confirmações'),'Financeiro consulta historico especifico de origem sem acesso geral a Chamados');
$pdo->exec("INSERT INTO materials(description) VALUES('Legado misto ficticio')");$mixed=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO material_purchases(material_id,purchase_date,quantity,total_cost,unit_cost) VALUES($mixed,'2026-11-01',3,45,15)");$purchase=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO tickets(ticket_number,client_id,occurred_at,request_text,service_type,status,materials_sold) VALUES('LEGADO-MISTO',1,'2026-11-10','Legado misto ficticio','remoto','aberto',1)");$legacy=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO ticket_materials(ticket_id,material_id,description,quantity,unit_price) VALUES($legacy,$mixed,'Legado misto ficticio',2,100);
INSERT INTO stock_movements(material_id,movement_type,quantity,purchase_id,ticket_id,created_by) VALUES($mixed,'entrada',3,$purchase,NULL,1),($mixed,'saida',2,NULL,$legacy,1);
INSERT INTO material_cost_lots(material_id,purchase_id,kind,available_quantity,unit_cost,legacy_unknown_quantity) VALUES($mixed,$purchase,'compra',1,15,2);
INSERT INTO material_cost_legacy_positions(ticket_id,material_id,original_quantity) VALUES($legacy,$mixed,2)");
costTicket($mixed,3,$legacy);costCheck(count(costActive($legacy))===1&&(int)costActive($legacy)[0]['quantity']===1,'Acrescentar unidade a legado registra somente nova saida comprovada');
costTicket($mixed,2,$legacy);costCheck(costActive($legacy)===[]&&(int)$pdo->query('SELECT returned_quantity FROM material_cost_legacy_positions WHERE ticket_id='.$legacy)->fetchColumn()===0,'Reducao devolve primeiro unidade nova sem exigir origem de unidades antigas ainda no cliente');
$before=costSnapshot();costTicket($mixed,1,$legacy);costCheck(costSnapshot()===$before,'Reducao que alcança legado exige confirmacao e desfaz transacao inteira');
costConfirm($legacy,$mixed,[$purchase=>'1'],'admin');costTicket($mixed,1,$legacy);
costCheck((int)$pdo->query('SELECT returned_quantity FROM material_cost_legacy_positions WHERE ticket_id='.$legacy)->fetchColumn()===1,'Administrador confirma devolucao parcial legada e custo antigo continua desconhecido');
$before=costSnapshot();costConfirm($legacy,$mixed,[$purchase=>'2']);costCheck(costSnapshot()===$before,'Confirmacoes usadas reservam origem e impedem atribuir duas vezes a mesma unidade legada');
costTicket($mixed,1,$legacy,['status'=>'fechado']);
$r=$pdo->query('SELECT * FROM receivables WHERE id=1')->fetch();costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'pay','receivable_id'=>'1','amount'=>$r['total_amount'],'payment_date'=>'2026-11-18','payment_method'=>'pix'],'financeiro');
$before=costSnapshot();costConfirm($legacy,$mixed,[$purchase=>'1']);costCheck(costSnapshot()===$before,'Quitacao impede confirmar origem mesmo para Financeiro');
$before=costSnapshot();costTicket($mixed,1,$legacy,['status'=>'cancelado']);costCheck($pdo->query('SELECT status FROM tickets WHERE id='.$legacy)->fetchColumn()==='fechado'&&costActive($legacy)===[],'Quitacao impede devolucao de material legado sem contornar bloqueio financeiro');

// Full transaction rollback when the financial limit rejects a physical return.
$pdo->exec("INSERT INTO clients(id,name,status,has_contract,due_day) VALUES(2,'Cliente parcial ficticio','ativo',0,20); INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date) VALUES(2,2,'2026-11','2026-10-16','2026-11-15','2026-11-20')");
$partial=costNewMaterial(2,'30');$tp=costTicket($partial,2,0,['client_id'=>'2','status'=>'fechado']);costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'pay','receivable_id'=>'2','amount'=>'150','payment_date'=>'2026-11-18','payment_method'=>'pix'],'financeiro');
$before=costSnapshot();costTicket($partial,1,$tp,['client_id'=>'2','status'=>'fechado']);costCheck(costSnapshot()===$before,'Retorno acima do saldo financeiro desfaz estoque, lotes, alocacoes, chamado e parcelas');
$before=$pdo->query('SELECT * FROM material_cost_allocations WHERE ticket_id='.$tp)->fetchAll();costTicket($partial,2,$tp,['client_id'=>'2','status'=>'fechado','materials'=>[['material_id'=>(string)$partial,'quantity'=>'2','unit_price'=>'75']]]);
costCheck($pdo->query('SELECT total_amount FROM receivables WHERE id=2')->fetchColumn()==='150.00'&&$pdo->query('SELECT * FROM material_cost_allocations WHERE ticket_id='.$tp)->fetchAll()===$before,'Reducao de preco ate saldo permitido quita sem reescrever custo');

$concurrent=costNewMaterial(1,'10');$tickets=[];
foreach(['a','b'] as $label){$pdo->exec("INSERT INTO tickets(ticket_number,client_id,occurred_at,request_text,service_type,status) VALUES('CONCORRENCIA-$label',1,'2026-11-10','Concorrencia ficticia','remoto','aberto')");$tickets[$label]=(int)$pdo->lastInsertId();}
$children=[];$pdo->beginTransaction();material_lock($pdo,$concurrent);
try{
    foreach($tickets as $label=>$tid){file_put_contents($folder.'/cost-worker-'.$label.'-input.json',json_encode(['material'=>$concurrent,'ticket'=>$tid]));$process=proc_open([PHP_BINARY,__DIR__.'/material-costs-worker.php',$label],[0=>['pipe','r'],1=>['file',$folder.'/cost-worker-'.$label.'-out.log','a'],2=>['file',$folder.'/cost-worker-'.$label.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);$children[$label]=$process;}
    foreach(array_keys($children) as $label){for($i=0;$i<50&&!file_exists($folder.'/cost-worker-'.$label.'-ready');$i++)usleep(100000);if(!file_exists($folder.'/cost-worker-'.$label.'-ready'))throw new RuntimeException('Worker de custo nao iniciou.');}
    usleep(200000);costCheck(!file_exists($folder.'/cost-worker-a-result.json')&&!file_exists($folder.'/cost-worker-b-result.json'),'Duas vendas aguardam bloqueio do mesmo material');$pdo->commit();$results=[];
    foreach($children as $label=>$process){$exit=proc_close($process);unset($children[$label]);costCheck($exit===0,'Worker de custo conclui '.$label);$results[]=json_decode(file_get_contents($folder.'/cost-worker-'.$label.'-result.json'),true);}
    costCheck(count(array_filter($results,static fn($r)=>$r['error']===null))===1&&material_cost_balance($pdo,$concurrent)===0,'Uma unica unidade so pode ser vendida por uma das transacoes concorrentes');material_cost_assert_balance($pdo,$concurrent);
}finally{if($pdo->inTransaction())$pdo->rollBack();foreach($children as $process){proc_terminate($process);proc_close($process);}}

$page=costHttp('materials.php?history='.$m);costCheck($page['status']===200&&str_contains($page['body'],'Custos por compra de origem')&&str_contains($page['body'],'60,0000'),'Historico apresenta custos por compra e devolucoes sem alterar Dashboard');
$before=costSnapshot();$r=costHttp('material-cost-origins.php',['csrf'=>'invalido','material_id'=>'1','ticket_id'=>'1','origins'=>[1=>'1']],'financeiro');costCheck($r['status']===419&&costSnapshot()===$before,'Confirmacao de origem exige CSRF valido');
$pdo->exec("UPDATE receivables SET competence='2026-10',cycle_start='2026-09-16',cycle_end='2026-10-15',due_date='2026-10-20',paid_amount=100,status='parcial' WHERE id=2; UPDATE payments SET amount=100 WHERE receivable_id=2; UPDATE ticket_billing_installments SET due_date='2026-10-20' WHERE ticket_id=$tp; UPDATE tickets SET occurred_at='2026-10-10 00:00:00' WHERE id=$tp");
$before=costSnapshot();costTicket($partial,2,$tp,['client_id'=>'2','status'=>'cancelado']);costCheck(costSnapshot()===$before,'Virada mensal impede devolucao com custos ativos mesmo havendo apenas pagamento parcial');

// A legacy return may be split across several explicitly confirmed purchase origins.
$pdo->exec("INSERT INTO materials(description) VALUES('Legado com duas origens ficticio')");$split=(int)$pdo->lastInsertId();$splitPurchases=[];
foreach([50,60] as $unit){$pdo->exec("INSERT INTO material_purchases(material_id,purchase_date,quantity,total_cost,unit_cost) VALUES($split,'2026-11-01',1,$unit,$unit)");$pid=(int)$pdo->lastInsertId();$splitPurchases[]=$pid;$pdo->exec("INSERT INTO stock_movements(material_id,movement_type,quantity,purchase_id,created_by) VALUES($split,'entrada',1,$pid,1); INSERT INTO material_cost_lots(material_id,purchase_id,kind,available_quantity,unit_cost,legacy_unknown_quantity) VALUES($split,$pid,'compra',0,$unit,1)");}
$pdo->exec("INSERT INTO tickets(ticket_number,client_id,occurred_at,request_text,service_type,status,materials_sold) VALUES('LEGADO-RATEIO',1,'2026-11-10','Teste rateio','remoto','aberto',1)");$ts=(int)$pdo->lastInsertId();$pdo->exec("INSERT INTO stock_movements(material_id,movement_type,quantity,ticket_id,created_by) VALUES($split,'saida',2,$ts,1); INSERT INTO ticket_materials(ticket_id,material_id,description,quantity,unit_price) VALUES($ts,$split,'Rateio ficticio',2,100); INSERT INTO material_cost_legacy_positions(ticket_id,material_id,original_quantity) VALUES($ts,$split,2)");
costConfirm($ts,$split,[$splitPurchases[0]=>'1']);$before=costSnapshot();costTicket($split,2,$ts,['status'=>'cancelado']);costCheck(costSnapshot()===$before,'Confirmacao incompleta do rateio recusa devolucao inteira');
costConfirm($ts,$split,[]);costCheck((int)$pdo->query('SELECT COUNT(*) FROM material_cost_legacy_confirmations WHERE ticket_id='.$ts.' AND revoked_at IS NOT NULL')->fetchColumn()===1,'Limpar preparacao preserva historico da confirmacao substituida');
costConfirm($ts,$split,[$splitPurchases[0]=>'1',$splitPurchases[1]=>'1']);costTicket($split,2,$ts,['status'=>'cancelado']);
costCheck(material_cost_balance($pdo,$split)===2&&(int)$pdo->query('SELECT COUNT(*) FROM material_cost_returns r JOIN material_cost_legacy_confirmations c ON c.id=r.legacy_confirmation_id WHERE c.ticket_id='.$ts)->fetchColumn()===2,'Devolucao legada aceita rateio completo entre compras corretas');
$tn=costTicket($split,1);costCheck(costActive($tn)[0]['unit_cost']==='60.0000','Retorno rateado mantem custo individual das compras');
