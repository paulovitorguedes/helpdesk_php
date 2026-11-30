<?php

declare(strict_types=1);

$host    = $_SERVER['HTTP_HOST'] ?? '';
$isLocal = str_starts_with($host, 'localhost')
    || str_starts_with($host, '127.0.0.1');

ini_set('display_errors', $isLocal ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();
$config = require __DIR__ . '/../config/config.php';

date_default_timezone_set('America/Sao_Paulo');

function db(): PDO
{
    static $pdo = null;
    global $config;
    if ($pdo instanceof PDO) return $pdo;
    $d = $config['db'];
    $dsn = "mysql:host={$d['host']};port={$d['port']};dbname={$d['name']};charset={$d['charset']}";
    $pdo = new PDO($dsn, $d['user'], $d['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
function money(float|int|string|null $v): string
{
    return 'R$ ' . number_format((float)$v, 2, ',', '.');
}
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}
function base_url(string $path = ''): string
{
    global $config;
    return rtrim($config['base_url'], '/') . ($path ? '/' . ltrim($path, '/') : '');
}
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $esperado = $_SESSION['csrf'] ?? '';
    $recebido = $_POST['csrf'] ?? '';

    if ($esperado === '' || $recebido === '' || !hash_equals($esperado, $recebido)) {
        http_response_code(419);
        exit('CSRF inválido. Recarregue a página e tente novamente.');
    }
}
function auth_user(): ?array
{
    return $_SESSION['user'] ?? null;
}
function require_auth(): void
{
    if (!auth_user()) redirect(base_url('login.php'));
}
function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = compact('type', 'msg');
}
function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}
function role_allowed(array $roles): bool
{
    $u = auth_user();
    return $u && in_array($u['role'], $roles, true);
}
function page_allowed(string $page): bool
{
    $roles = match ($page) {
        'dashboard.php', 'clients.php', 'materials.php',
        'payables.php', 'receivables.php', 'receivable_report.php',
        'receivable_report_wa.php', 'reports.php' => ['admin', 'financeiro'],
        'tickets.php' => ['admin', 'tecnico'],
        'users.php' => ['admin'],
        default => [],
    };

    return role_allowed($roles);
}
function require_page_access(string $page): void
{
    require_auth();
    if (!page_allowed($page)) {
        http_response_code(403);
        exit('Acesso negado.');
    }
    require_once __DIR__.'/financial_closure.php';
    try{financial_closure_run(db());}
    catch(Throwable $error){error_log('Fechamento financeiro não concluído: '.$error->getMessage());http_response_code(503);exit('Não foi possível concluir o fechamento financeiro. Nenhum novo lançamento deve ser realizado até a conferência.');}
}
function auth_home_url(): string
{
    return base_url(role_allowed(['tecnico']) ? 'tickets.php' : 'dashboard.php');
}
function cycle_from_close_date(string $closeDate): array
{
    $end = new DateTimeImmutable($closeDate);
    $start = $end->modify('-1 month')->setDate((int)$end->modify('-1 month')->format('Y'), (int)$end->modify('-1 month')->format('m'), 16);
    return [$start->format('Y-m-d'), $end->format('Y-m-d')];
}

require_once __DIR__ . '/pagination.php';
