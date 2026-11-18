<?php
require_once __DIR__.'/../src/layout.php';
require_once __DIR__.'/../src/ticket_finance.php';
require_once __DIR__.'/../src/material_cost.php';
require_page_access('materials.php');
$pdo=db();$material=(int)($_POST['material_id']??$_GET['material_id']??0);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf_check();
    try{
        if(!is_array($_POST['origins']??[]))throw new RuntimeException('Informe as quantidades por compra.');
        $origins=[];
        foreach(($_POST['origins']??[]) as $id=>$qty){if(!is_string($qty))throw new RuntimeException('Quantidade inválida.');if(trim($qty)===''||trim($qty)==='0')continue;$origins[]=['purchase_id'=>$id,'quantity'=>$qty];}
        material_cost_confirm($pdo,(int)($_POST['ticket_id']??0),$material,$origins,(int)auth_user()['id']);
        flash('success','Origem registrada. O estoque será devolvido somente ao concluir a alteração elegível do chamado.');
    }catch(Throwable $e){if($e instanceof PDOException){error_log($e->getMessage());flash('danger','Não foi possível confirmar a origem. Nenhuma alteração parcial foi mantida.');}else{flash('danger',$e->getMessage());}}
    redirect(base_url('material-cost-origins.php?material_id='.$material));
}
$s=$pdo->prepare('SELECT id,description FROM materials WHERE id=? AND deleted_at IS NULL');$s->execute([$material]);$m=$s->fetch();
if(!$m){flash('danger','Material não encontrado.');redirect(base_url('materials.php'));}
$s=$pdo->prepare('SELECT p.id,p.purchase_date,p.unit_cost,l.available_quantity,l.legacy_unknown_quantity FROM material_purchases p JOIN material_cost_lots l ON l.purchase_id=p.id AND l.kind=\'compra\' WHERE p.material_id=? ORDER BY p.purchase_date,p.id');$s->execute([$material]);$purchases=$s->fetchAll();
$s=$pdo->prepare('SELECT b.*,t.ticket_number FROM material_cost_legacy_positions b JOIN tickets t ON t.id=b.ticket_id WHERE b.material_id=? AND b.original_quantity>b.returned_quantity AND t.status<>\'cancelado\' AND t.deleted_at IS NULL ORDER BY t.id');$s->execute([$material]);$positions=$s->fetchAll();
$s=$pdo->prepare('SELECT c.*,t.ticket_number,p.purchase_date,u.name author FROM material_cost_legacy_confirmations c JOIN tickets t ON t.id=c.ticket_id JOIN material_purchases p ON p.id=c.purchase_id JOIN users u ON u.id=c.confirmed_by WHERE c.material_id=? ORDER BY c.id DESC');$s->execute([$material]);$history=$s->fetchAll();
render_header('Origem dos materiais');
?>
<div class="card"><div class="card-body">
<h5><?= e($m['description']) ?></h5>
<p>A confirmação abaixo identifica a compra da peça que será devolvida de um chamado antigo. Ela não altera o custo da venda antiga nem movimenta o estoque.</p>
<a class="btn btn-outline-secondary mb-3" href="<?= e(base_url('materials.php?history='.$material)) ?>">Voltar ao histórico</a>
<?php foreach($positions as $b): $reason=ticket_monthly_lock_reason($pdo,(int)$b['ticket_id']);$locked=$reason!==null||finance_ticket_locked($pdo,(int)$b['ticket_id']); ?>
<div class="border rounded p-3 mb-3">
<h6>Chamado <?= e($b['ticket_number']) ?> — <?= (int)$b['original_quantity']-(int)$b['returned_quantity'] ?> unidade(s) sem origem histórica comprovada</h6>
<?php if($locked): ?><p class="text-secondary">Chamado bloqueado. A confirmação de origem não libera devoluções.</p>
<?php else: ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="material_id" value="<?= $material ?>"><input type="hidden" name="ticket_id" value="<?= (int)$b['ticket_id'] ?>">
<p>Informe somente a quantidade legada que pretende devolver agora, distribuída nas compras corretas. Salvar substitui confirmações anteriores ainda não utilizadas; deixar todas vazias remove essa preparação.</p>
<?php foreach($purchases as $p): if((int)$p['legacy_unknown_quantity']===0)continue; ?>
<label class="form-label d-block">Compra #<?= (int)$p['id'] ?> — <?= e(date('d/m/Y',strtotime($p['purchase_date']))) ?> — custo R$ <?= number_format((float)$p['unit_cost'],4,',','.') ?>
<input class="form-control" type="number" min="0" step="1" name="origins[<?= (int)$p['id'] ?>]" aria-label="Quantidade da compra <?= (int)$p['id'] ?>"></label>
<?php endforeach; ?>
<button class="btn btn-primary">Salvar origens da devolução</button>
</form>
<?php endif; ?></div>
<?php endforeach; ?>
<?php if(!$positions): ?><p>Não há peças legadas pendentes de origem neste material.</p><?php endif; ?>
<h6>Histórico de confirmações</h6>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Registro</th><th>Chamado</th><th>Compra</th><th>Quantidade</th><th>Utilizada</th><th>Responsável</th><th>Situação</th></tr></thead><tbody>
<?php foreach($history as $h): ?><tr><td><?= e($h['confirmed_at']) ?></td><td><?= e($h['ticket_number']) ?></td><td>#<?= (int)$h['purchase_id'] ?> — <?= e($h['purchase_date']) ?></td><td><?= (int)$h['quantity'] ?></td><td><?= (int)$h['used_quantity'] ?></td><td><?= e($h['author']) ?></td><td><?= $h['revoked_at']!==null?'Substituída':((int)$h['used_quantity']>0?'Utilizada':'Preparada') ?></td></tr><?php endforeach; ?>
</tbody></table></div></div></div>
<?php render_footer(); ?>
