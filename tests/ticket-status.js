const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');
function element(data = {}) {
  return Object.assign({disabled: false, listeners: {}, addEventListener(name, fn) { this.listeners[name] = fn; }}, data);
}
const status = element();
const date = element({value: '2026-11-14', dataset: {statusToday: '2026-11-18'}});
const opening = element({value: '2026-11-10'});
const row = element({dataset: {ticketEdit: '/tickets.php?client_id=2&edit=9'}});
let ready;
let selected = '';
let assigned = null;
let checks = 0;
const check = (condition, label) => { assert.ok(condition, label); checks++; };
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/assets/js/ticket-status.js'), 'utf8'), {
  document: {
    addEventListener(name, fn) { assert.equal(name, 'DOMContentLoaded'); ready = fn; },
    querySelector(selector) { return selector === 'select[name="status"]' ? status : selector === '[data-status-date]' ? date : selector === 'input[name="occurred_at"]' ? opening : null; },
    querySelectorAll() { return [row]; }
  },
  window: {getSelection() { return {toString() { return selected; }}; }, location: {assign(url) { assigned = url; }}}
});
ready();
check(date.min === '2026-11-10', 'Calendario nao permite data anterior a abertura');
opening.value = '2026-11-12'; opening.listeners.change();
check(date.min === '2026-11-12', 'Alteracao da abertura atualiza limite do calendario');
status.listeners.change(); check(date.value === '2026-11-18', 'Nova transicao usa hoje');
date.value = '2026-12-10'; date.disabled = true; status.listeners.change();
check(date.value === '2026-12-10', 'Data bloqueada nao e reescrita pelo controle de status');
date.disabled = false; status.disabled = true; status.listeners.change();
check(date.value === '2026-12-10', 'Status bloqueado nao altera data');
status.disabled = false; date.value = '2026-12-05'; date.listeners.input(); status.listeners.change();
check(date.value === '2026-12-05', 'Data escolhida manualmente antes do status nao e perdida');
date.value = ''; date.listeners.change(); status.listeners.change();
check(date.value === '2026-11-18', 'Data limpa volta ao padrao atual na transicao');
const plainTarget = {closest() { return null; }};
function click(changes = {}) {
  assigned = null; row.listeners.click(Object.assign({target: plainTarget, button: 0}, changes));
}
click(); check(assigned === row.dataset.ticketEdit, 'Clique na linha abre o mesmo chamado com filtros');
for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey', 'altKey']) {
  click({[modifier]: true}); check(assigned === null, 'Clique modificado nao sequestra navegacao: ' + modifier);
}
click({button: 1}); check(assigned === null, 'Botao intermediario nao aciona linha');
click({defaultPrevented: true}); check(assigned === null, 'Acao ja tratada e respeitada');
click({target: {closest() { return {}; }}}); check(assigned === null, 'Link interno conserva acao propria');
selected = 'numero selecionado'; click(); check(assigned === null, 'Selecionar texto nao abre edicao'); selected = '';
for (const key of ['Enter', ' ']) {
  assigned = null; let prevented = false;
  row.listeners.keydown({key, target: row, preventDefault() { prevented = true; }});
  check(assigned === row.dataset.ticketEdit && prevented, 'Linha pode ser ativada por teclado: ' + key);
}
assigned = null; row.listeners.keydown({key: 'Enter', target: plainTarget, preventDefault() { throw Error('Nao deveria tratar filho'); }});
check(assigned === null, 'Tecla de elemento interno conserva acao propria');
console.log(JSON.stringify({checks, failures: []}));
