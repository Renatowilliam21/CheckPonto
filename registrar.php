<?php
require __DIR__ . '/config.php';
header('Content-Type: text/plain; charset=UTF-8');

// Tempo mínimo entre duas batidas da MESMA pessoa. Se ela encostar o cartão de novo antes disso,
// a leitura é ignorada; depois disso, a nova leitura vira a saída.
const PAUSA_ENTRE_BATIDAS = 5; // segundos

function responder(string $texto, int $codigoHttp = 200): never {
    http_response_code($codigoHttp);
    echo $texto;
    exit;
}

// Tira acentos: o display LCD do leitor não mostra acentuação
function texto_simples(string $texto): string {
    $texto = strtr($texto, [
        'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A',
        'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','Í'=>'I','Ì'=>'I','Î'=>'I','Ï'=>'I',
        'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','Ó'=>'O','Ò'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U',
        'ç'=>'c','Ç'=>'C','ñ'=>'n','Ñ'=>'N',
    ]);
    return preg_replace('/[^\x20-\x7E]/', '', $texto);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') responder('ERRO|REQUISICAO', 405);

$token = trim($_POST['token'] ?? '');
$uid   = normalizar_uid($_POST['uid'] ?? '');
if ($token === '' || strlen($uid) < 8 || strlen($uid) > 20) responder('ERRO|REQUISICAO', 400);

$pdo = db();

// 1) O terminal é legítimo?
$st = $pdo->prepare('SELECT id, laboratorio_id FROM terminais WHERE token = ?');
$st->execute([$token]);
$terminal = $st->fetch();
if (!$terminal) responder('ERRO|TOKEN', 401);

// 2) De quem é o cartão?
$st = $pdo->prepare('SELECT id, nome, ativo FROM usuarios WHERE uid_cartao = ?');
$st->execute([$uid]);
$usuario = $st->fetch();

if (!$usuario) {
    // Guarda o código lido para o professor poder vincular o cartão a alguém
    $st = $pdo->prepare('SELECT COUNT(*) FROM leituras_desconhecidas
                          WHERE uid = ? AND terminal_id = ? AND data_hora >= (NOW() - INTERVAL 10 SECOND)');
    $st->execute([$uid, $terminal['id']]);
    if ((int)$st->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO leituras_desconhecidas (uid, terminal_id) VALUES (?, ?)')
            ->execute([$uid, $terminal['id']]);
    }
    responder('NEGADO|DESCONHECIDO');
}
if (!(int)$usuario['ativo']) responder('NEGADO|INATIVO');

$nomeCurto = substr(texto_simples(str_replace('|', ' ', primeiro_nome($usuario['nome']))), 0, 16);

// 3) Leitura repetida?
$st = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, data_hora, NOW()) FROM registros_ponto
                      WHERE usuario_id = ? ORDER BY data_hora DESC LIMIT 1');
$st->execute([$usuario['id']]);
$segundos = $st->fetchColumn();
if ($segundos !== false && $segundos !== null && (int)$segundos < PAUSA_ENTRE_BATIDAS) responder('REPETIDO|' . $nomeCurto);

// 4) Entrada ou saída?
$tipo = proximo_tipo_ponto($pdo, (int)$usuario['id']);

// 5) Projeto: o projeto ativo da pessoa que pertence ao laboratório deste terminal (se houver)
$st = $pdo->prepare('SELECT p.id FROM projetos p
                      JOIN participantes_projetos pp ON pp.projeto_id = p.id
                      WHERE pp.usuario_id = ? AND p.ativo = 1 AND p.laboratorio_id = ?
                      ORDER BY p.id LIMIT 1');
$st->execute([$usuario['id'], $terminal['laboratorio_id']]);
$projetoId = $st->fetchColumn() ?: null;

// 6) Grava
$pdo->prepare('INSERT INTO registros_ponto (usuario_id, tipo, terminal_id, projeto_id) VALUES (?, ?, ?, ?)')
    ->execute([$usuario['id'], $tipo, $terminal['id'], $projetoId]);

responder('OK|' . strtoupper($tipo === 'entrada' ? 'ENTRADA' : 'SAIDA') . '|' . $nomeCurto);