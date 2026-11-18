<?php
if(!defined('PHP_VERSION_ID'))exit;
function render_material_cost_history(PDO $pdo,int $material):void
{
    if(!material_cost_active())return;
    $s=$pdo->prepare('SELECT a.quantity,a.returned_quantity,a.unit_cost,l.purchase_id,t.ticket_number,sm.created_at FROM material_cost_allocations a JOIN material_cost_lots l ON l.id=a.lot_id JOIN tickets t ON t.id=a.ticket_id JOIN stock_movements sm ON sm.id=a.movement_id WHERE a.material_id=? ORDER BY a.id DESC');$s->execute([$material]);$rows=$s->fetchAll(PDO::FETCH_ASSOC);
    $s=$pdo->prepare('SELECT COALESCE(SUM(original_quantity-returned_quantity),0) FROM material_cost_legacy_positions WHERE material_id=?');$s->execute([$material]);$unknown=(int)$s->fetchColumn();
    ?>
    <h6>Custos por compra de origem</h6>
    <?php if($unknown): ?><p class="small text-secondary"><?= $unknown ?> unidade(s) em chamados antigos permanecem sem custo histórico comprovado. Confirmar uma devolução não recalcula essas vendas.</p><?php endif; ?>
    <div class="table-responsive mb-3"><table class="table table-sm"><thead><tr><th>Saída</th><th>Chamado</th><th>Compra</th><th>Quantidade</th><th>Devolvida</th><th>Custo unitário</th><th>Custo em uso</th></tr></thead><tbody>
    <?php foreach($rows as $r): ?><tr><td><?= e($r['created_at']) ?></td><td><?= e($r['ticket_number']) ?></td><td>#<?= (int)$r['purchase_id'] ?></td><td><?= (int)$r['quantity'] ?></td><td><?= (int)$r['returned_quantity'] ?></td><td>R$ <?= number_format((float)$r['unit_cost'],4,',','.') ?></td><td>R$ <?= number_format(((int)$r['quantity']-(int)$r['returned_quantity'])*(float)$r['unit_cost'],2,',','.') ?></td></tr><?php endforeach; ?>
    <?php if(!$rows): ?><tr><td colspan="7">Nenhuma saída com custo de origem registrado após a ativação.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php
}
