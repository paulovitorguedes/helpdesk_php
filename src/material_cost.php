<?php
declare(strict_types=1);
require_once __DIR__.'/material_rules.php';

function material_cost_active():bool { return true; }
function material_cost_integer(mixed $value,bool $zero=true):int
{
    return material_whole_quantity($value,'A quantidade de origem',$zero,9999999999);
}
function material_cost_require_transaction(PDO $pdo):void
{
    if(!$pdo->inTransaction())throw new LogicException('Custo e estoque exigem transacao conjunta.');
}
function material_cost_balance(PDO $pdo,int $material):int
{
    $s=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN movement_type='saida' THEN -quantity ELSE quantity END),0) FROM stock_movements WHERE material_id=?");$s->execute([$material]);return material_cost_integer($s->fetchColumn());
}
function material_cost_assert_balance(PDO $pdo,int $material):void
{
    $s=$pdo->prepare('SELECT COALESCE(SUM(available_quantity),0) FROM material_cost_lots WHERE material_id=?');$s->execute([$material]);
    if(material_cost_integer($s->fetchColumn())!==material_cost_balance($pdo,$material))throw new RuntimeException('O saldo por origem precisa de conferência. Nenhuma alteração foi mantida.');
}
function material_cost_register_purchase(PDO $pdo,int $purchase):void
{
    if(!material_cost_active())return;material_cost_require_transaction($pdo);
    $s=$pdo->prepare('SELECT * FROM material_purchases WHERE id=?');$s->execute([$purchase]);$p=$s->fetch(PDO::FETCH_ASSOC);if(!$p)throw new RuntimeException('Compra não encontrada.');
    material_lock($pdo,(int)$p['material_id']);
    $s=$pdo->prepare("INSERT INTO material_cost_lots(material_id,purchase_id,kind,available_quantity,unit_cost) VALUES(?,?,'compra',?,?)");$s->execute([(int)$p['material_id'],$purchase,material_cost_integer($p['quantity'],false),$p['unit_cost']]);
    material_cost_assert_balance($pdo,(int)$p['material_id']);
}
function material_cost_process_movements(PDO $pdo,int $ticket,int $after):void
{
    if(!material_cost_active())return;material_cost_require_transaction($pdo);
    $s=$pdo->prepare('SELECT * FROM stock_movements WHERE ticket_id=? AND id>? ORDER BY id');$s->execute([$ticket,$after]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $m){
        if($m['movement_type']==='saida')material_cost_issue($pdo,$ticket,(int)$m['material_id'],material_cost_integer($m['quantity'],false),(int)$m['id']);
        elseif($m['movement_type']==='entrada')material_cost_return($pdo,$ticket,(int)$m['material_id'],material_cost_integer($m['quantity'],false),(int)$m['id']);
        else throw new RuntimeException('Movimento de estoque sem regra de origem.');
    }
}
function material_cost_purchase_protected(PDO $pdo,int $purchase):bool
{
    if(!material_cost_active())return false;
    $s=$pdo->prepare('SELECT COUNT(*) FROM material_cost_allocations a JOIN material_cost_lots l ON l.id=a.lot_id WHERE l.purchase_id=?');$s->execute([$purchase]);if($s->fetchColumn()>0)return true;
    $s=$pdo->prepare('SELECT COUNT(*) FROM material_cost_legacy_confirmations WHERE purchase_id=?');$s->execute([$purchase]);return $s->fetchColumn()>0;
}
function material_cost_sync_purchase(PDO $pdo,array $p):void
{
    if(!material_cost_active())return;material_cost_require_transaction($pdo);
    if(material_cost_purchase_protected($pdo,(int)$p['id']))throw new RuntimeException('A compra possui custo de saída ou origem confirmada e está protegida.');
    $s=$pdo->prepare("SELECT * FROM material_cost_lots WHERE purchase_id=? AND kind='compra' FOR UPDATE");$s->execute([(int)$p['id']]);$lot=$s->fetch(PDO::FETCH_ASSOC);
    if(!$lot||material_cost_integer($lot['legacy_unknown_quantity'])!==0)throw new RuntimeException('O custo desta compra legada precisa de conferência antes de corrigir os valores.');
    $s=$pdo->prepare('UPDATE material_cost_lots SET available_quantity=?,unit_cost=? WHERE id=?');$s->execute([material_cost_integer($p['quantity'],false),$p['unit_cost'],(int)$lot['id']]);material_cost_assert_balance($pdo,(int)$p['material_id']);
}
/** Record a new outflow. The caller has locked all affected materials in ascending order. */
function material_cost_issue(PDO $pdo,int $ticket,int $material,int $quantity,int $movement):void
{
    if(!material_cost_active())return;material_cost_require_transaction($pdo);$remaining=material_cost_integer($quantity,false);
    // Return movement ids provide persistent ordering even if timestamps tie.
    // Purchases use their own ascending date/id, rather than the return-lot id ordering.
    $s=$pdo->prepare("SELECT l.* FROM material_cost_lots l JOIN material_purchases p ON p.id=l.purchase_id WHERE l.material_id=? AND l.available_quantity>0 ORDER BY CASE WHEN l.kind='devolucao' THEN 0 ELSE 1 END,CASE WHEN l.kind='devolucao' THEN l.return_movement_id END DESC,CASE WHEN l.kind='devolucao' THEN l.id END DESC,p.purchase_date,p.id,l.id FOR UPDATE");$s->execute([$material]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $lot){
        if(!$remaining)break;$take=min($remaining,(int)$lot['available_quantity']);
        $q=$pdo->prepare('UPDATE material_cost_lots SET available_quantity=available_quantity-? WHERE id=? AND available_quantity>=?');$q->execute([$take,(int)$lot['id'],$take]);if($q->rowCount()!==1)throw new RuntimeException('O saldo de origem mudou. Reabra o chamado.');
        $q=$pdo->prepare('INSERT INTO material_cost_allocations(ticket_id,material_id,movement_id,lot_id,quantity,unit_cost) VALUES(?,?,?,?,?,?)');$q->execute([$ticket,$material,$movement,(int)$lot['id'],$take,$lot['unit_cost']]);$remaining-=$take;
    }
    if($remaining)throw new RuntimeException('Não há saldo de origem confirmado para esta saída. Nenhuma alteração foi mantida.');
    material_cost_assert_balance($pdo,$material);
}
function material_cost_return_lot(PDO $pdo,int $material,int $purchase,string $cost,int $quantity,int $movement,?int $allocation,?int $confirmation):void
{
    $s=$pdo->prepare("INSERT INTO material_cost_lots(material_id,purchase_id,kind,available_quantity,unit_cost,return_movement_id) VALUES(?,?,'devolucao',?,?,?)");$s->execute([$material,$purchase,$quantity,$cost,$movement]);$lot=(int)$pdo->lastInsertId();
    $s=$pdo->prepare('INSERT INTO material_cost_returns(movement_id,lot_id,allocation_id,legacy_confirmation_id,quantity) VALUES(?,?,?,?,?)');$s->execute([$movement,$lot,$allocation,$confirmation,$quantity]);
}
function material_cost_return(PDO $pdo,int $ticket,int $material,int $quantity,int $movement):void
{
    if(!material_cost_active())return;material_cost_require_transaction($pdo);$remaining=material_cost_integer($quantity,false);
    $s=$pdo->prepare('SELECT a.*,l.purchase_id FROM material_cost_allocations a JOIN material_cost_lots l ON l.id=a.lot_id WHERE a.ticket_id=? AND a.material_id=? AND a.quantity>a.returned_quantity ORDER BY a.id DESC FOR UPDATE');$s->execute([$ticket,$material]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $a){if(!$remaining)break;$take=min($remaining,(int)$a['quantity']-(int)$a['returned_quantity']);
        $q=$pdo->prepare('UPDATE material_cost_allocations SET returned_quantity=returned_quantity+? WHERE id=?');$q->execute([$take,(int)$a['id']]);
        material_cost_return_lot($pdo,$material,(int)$a['purchase_id'],$a['unit_cost'],$take,$movement,(int)$a['id'],null);$remaining-=$take;
    }
    if($remaining){
        $s=$pdo->prepare('SELECT * FROM material_cost_legacy_positions WHERE ticket_id=? AND material_id=? FOR UPDATE');$s->execute([$ticket,$material]);$position=$s->fetch(PDO::FETCH_ASSOC);
        if(!$position||$remaining>(int)$position['original_quantity']-(int)$position['returned_quantity'])throw new RuntimeException('A quantidade legada precisa de conferência.');
        $s=$pdo->prepare('SELECT c.*,p.unit_cost FROM material_cost_legacy_confirmations c JOIN material_purchases p ON p.id=c.purchase_id WHERE c.ticket_id=? AND c.material_id=? AND c.revoked_at IS NULL AND c.quantity>c.used_quantity ORDER BY c.id FOR UPDATE');$s->execute([$ticket,$material]);$origins=$s->fetchAll(PDO::FETCH_ASSOC);
        $confirmed=array_sum(array_map(static fn($o)=>(int)$o['quantity']-(int)$o['used_quantity'],$origins));
        if($confirmed!==$remaining)throw new RuntimeException('Devolução legada: Administrador ou Financeiro deve confirmar em Materiais a compra de origem de '.$remaining.' unidade(s) antes de concluir. Nenhuma alteração foi mantida.');
        foreach($origins as $o){$take=(int)$o['quantity']-(int)$o['used_quantity'];material_cost_return_lot($pdo,$material,(int)$o['purchase_id'],$o['unit_cost'],$take,$movement,null,(int)$o['id']);$q=$pdo->prepare('UPDATE material_cost_legacy_confirmations SET used_quantity=quantity WHERE id=?');$q->execute([(int)$o['id']]);}
        $s=$pdo->prepare('UPDATE material_cost_legacy_positions SET returned_quantity=returned_quantity+? WHERE ticket_id=? AND material_id=?');$s->execute([$remaining,$ticket,$material]);
    }
    material_cost_assert_balance($pdo,$material);
}

function material_cost_confirm(PDO $pdo,int $ticket,int $material,array $origins,int $author):void
{
    if(count($origins)>50)throw new RuntimeException('Limite de origens excedido.');
    $owned=finance_gate_enter($pdo);
    try{
        $pdo->beginTransaction();
        $s=$pdo->prepare('SELECT role FROM users WHERE id=?');$s->execute([$author]);if(!in_array($s->fetchColumn(),['admin','financeiro'],true))throw new RuntimeException('Somente Administrador e Financeiro podem confirmar a origem.');
        $s=$pdo->prepare('SELECT status,deleted_at FROM tickets WHERE id=? FOR UPDATE');$s->execute([$ticket]);$t=$s->fetch(PDO::FETCH_ASSOC);
        if(!$t||$t['deleted_at']!==null||$t['status']==='cancelado'||ticket_monthly_lock_reason($pdo,$ticket,null,true)!==null||finance_ticket_locked($pdo,$ticket))throw new RuntimeException('O chamado está bloqueado ou não permite devolução.');
        material_lock($pdo,$material);
        $s=$pdo->prepare('SELECT * FROM material_cost_legacy_positions WHERE ticket_id=? AND material_id=? FOR UPDATE');$s->execute([$ticket,$material]);$position=$s->fetch(PDO::FETCH_ASSOC);
        if(!$position)throw new RuntimeException('Não existe saldo legado para este chamado/material.');
        $s=$pdo->prepare('UPDATE material_cost_legacy_confirmations SET revoked_at=CURRENT_TIMESTAMP,revoked_by=? WHERE ticket_id=? AND material_id=? AND used_quantity=0 AND revoked_at IS NULL');$s->execute([$author,$ticket,$material]);
        $seen=[];$total=0;
        foreach($origins as $origin){
            $purchase=filter_var($origin['purchase_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$quantity=material_cost_integer($origin['quantity']??'',false);
            if(!$purchase||isset($seen[$purchase]))throw new RuntimeException('Compra inválida ou repetida.');$seen[$purchase]=true;
            $s=$pdo->prepare("SELECT l.legacy_unknown_quantity,p.material_id FROM material_cost_lots l JOIN material_purchases p ON p.id=l.purchase_id WHERE l.purchase_id=? AND l.kind='compra' FOR UPDATE");$s->execute([$purchase]);$p=$s->fetch(PDO::FETCH_ASSOC);
            if(!$p||(int)$p['material_id']!==$material)throw new RuntimeException('A compra deve pertencer ao material informado.');
            $s=$pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM material_cost_legacy_confirmations WHERE purchase_id=? AND revoked_at IS NULL');$s->execute([$purchase]);
            if($quantity>(int)$p['legacy_unknown_quantity']-(int)$s->fetchColumn())throw new RuntimeException('A quantidade confirmada ultrapassa as unidades legadas disponíveis desta compra.');
            $total+=$quantity;if($total>(int)$position['original_quantity']-(int)$position['returned_quantity'])throw new RuntimeException('A quantidade confirmada ultrapassa o saldo legado do chamado.');
            $s=$pdo->prepare('INSERT INTO material_cost_legacy_confirmations(ticket_id,material_id,purchase_id,quantity,confirmed_by) VALUES(?,?,?,?,?)');$s->execute([$ticket,$material,$purchase,$quantity,$author]);
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    finally{finance_gate_leave($pdo,$owned);}
}

/** One-time initial stock assignment from explicitly verified purchase origins. */
function material_cost_seed(PDO $pdo,array $opening):void
{
    material_cost_require_transaction($pdo);
    // Lock the complete material range before the first consistent read. This also
    // excludes purchases/new materials during the one-time activation transaction.
    $materialIds=$pdo->query('SELECT id FROM materials ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
    if((int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE movement_type='ajuste' OR quantity<>FLOOR(quantity) OR quantity<=0 OR (movement_type='entrada' AND purchase_id IS NULL AND ticket_id IS NULL) OR (movement_type='saida' AND ticket_id IS NULL)")->fetchColumn())throw new RuntimeException('Existem movimentos excepcionais pendentes de conferência.');
    foreach(['material_cost_lots','material_cost_legacy_positions','material_cost_legacy_confirmations','material_cost_allocations','material_cost_returns'] as $table)if((int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn())throw new RuntimeException('Origens já inicializadas; não repetir.');
    foreach($materialIds as $id){
        $quantity=material_cost_balance($pdo,(int)$id);$confirmed=0;
        $s=$pdo->prepare('SELECT * FROM material_purchases WHERE material_id=? ORDER BY purchase_date,id');$s->execute([$id]);
        foreach($s->fetchAll(PDO::FETCH_ASSOC) as $p){$available=material_cost_integer($opening[(int)$p['id']]??0);$bought=material_cost_integer($p['quantity'],false);if($available>$bought)throw new RuntimeException('Conferência de saldo maior que a compra.');$confirmed+=$available;unset($opening[(int)$p['id']]);
            $q=$pdo->prepare("INSERT INTO material_cost_lots(material_id,purchase_id,kind,available_quantity,unit_cost,legacy_unknown_quantity) VALUES(?,?,'compra',?,?,?)");$q->execute([$id,(int)$p['id'],$available,$p['unit_cost'],$bought-$available]);
        }
        if($quantity!==$confirmed)throw new RuntimeException('O estoque atual diverge das origens confirmadas; ativação recusada.');
        material_cost_assert_balance($pdo,(int)$id);
    }
    if($opening)throw new RuntimeException('Compra de origem inicial não encontrada.');
    $rows=$pdo->query("SELECT t.id ticket_id,tm.material_id,SUM(tm.quantity) quantity FROM tickets t JOIN ticket_materials tm ON tm.ticket_id=t.id WHERE t.status<>'cancelado' GROUP BY t.id,tm.material_id ORDER BY t.id,tm.material_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r){if($r['material_id']===null)throw new RuntimeException('Item legado sem material precisa de conferência.');$qty=material_cost_integer($r['quantity'],false);
        $s=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN movement_type='saida' THEN quantity ELSE -quantity END),0) FROM stock_movements WHERE ticket_id=? AND material_id=?");$s->execute([(int)$r['ticket_id'],(int)$r['material_id']]);if(material_cost_integer($s->fetchColumn())!==$qty)throw new RuntimeException('Itens e saídas legadas precisam de conferência.');
        $s=$pdo->prepare('INSERT INTO material_cost_legacy_positions(ticket_id,material_id,original_quantity) VALUES(?,?,?)');$s->execute([(int)$r['ticket_id'],(int)$r['material_id'],$qty]);
    }
}
