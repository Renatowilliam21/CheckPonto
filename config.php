<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

date_default_timezone_set('America/Fortaleza');

if (file_exists(__DIR__ . '/libs/PHPMailer/src/PHPMailer.php')) {
    require_once __DIR__ . '/libs/PHPMailer/src/Exception.php';
    require_once __DIR__ . '/libs/PHPMailer/src/PHPMailer.php';
    require_once __DIR__ . '/libs/PHPMailer/src/SMTP.php';
}

// ---- Ajuste aqui ----
const DB_HOST = 'db';
const DB_NAME = 'lisa';
const DB_USER = 'checkponto';
const DB_PASS = '1234';
// Client ID criado no Google Cloud Console (OAuth 2.0 > ID do cliente da Web)
const GOOGLE_CLIENT_ID = '159228944010-6kdnvrqh7qq1c4dk3abht8ernvp15kid.apps.googleusercontent.com';
// E-mail e senha de app do Gmail usados para enviar os e-mails de redefinição de senha.
// A senha de app é gerada em myaccount.google.com/apppasswords (exige verificação em duas etapas).
const SMTP_USUARIO = 'seuemail@gmail.com';
const SMTP_SENHA_APP = 'sua_senha_de_app_de_16_letras';
const SMTP_REMETENTE_NOME = 'CheckPonto LISA';
// ---------------------

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        try {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER, DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => 5,
                ]
            );
        } catch (PDOException $e) {
            http_response_code(503);
            if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'registrar.php') {
                header('Content-Type: text/plain; charset=UTF-8');
                exit('ERRO|BANCO');
            }
            header('Content-Type: text/html; charset=UTF-8');
            exit('<!DOCTYPE html><meta charset="UTF-8"><body style="font-family:sans-serif;padding:32px;line-height:1.5">'
               . '<h2>Banco de dados indisponível</h2>'
               . '<p>O sistema não conseguiu falar com o banco de dados. Confirme que o <strong>MySQL</strong> '
               . 'está ligado no painel do XAMPP e que o nome do banco no <code>config.php</code> está correto.</p></body>');
        }
    }
    return $pdo;
} 

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// Padroniza o código de um cartão: só letras/números hexadecimais, em maiúsculas
function normalizar_uid(string $uid): string {
    return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $uid));
}

// Decide se a próxima batida da pessoa é "entrada" ou "saida".
// Só vira "saida" se a última batida foi uma entrada feita HOJE.
function proximo_tipo_ponto(PDO $pdo, int $usuarioId): string {
    $st = $pdo->prepare('SELECT tipo, DATE(data_hora) = CURDATE() AS hoje
                          FROM registros_ponto WHERE usuario_id = ? ORDER BY data_hora DESC LIMIT 1');
    $st->execute([$usuarioId]);
    $ultimo = $st->fetch();
    return ($ultimo && $ultimo['tipo'] === 'entrada' && (int)$ultimo['hoje'] === 1) ? 'saida' : 'entrada';
}

function iniciais_nome(string $nome): string {
    $partes = preg_split('/\s+/', trim($nome));
    $i = mb_strtoupper(mb_substr($partes[0], 0, 1));
    if (count($partes) > 1) $i .= mb_strtoupper(mb_substr(end($partes), 0, 1));
    return $i;
}

// Bloqueia o acesso à página se o perfil da pessoa logada não estiver na lista permitida
function exigir_perfil(array $perfisPermitidos): void {
    $perfilAtual = $_SESSION['usuario']['perfil'] ?? '';
    if (!in_array($perfilAtual, $perfisPermitidos, true)) {
        $_SESSION['flash_erro'] = 'Você não tem permissão para acessar essa página.';
        header('Location: painel.php');
        exit;
    }
}

// Envia um e-mail de texto simples direto pelo Gmail, via SMTP (usa a biblioteca PHPMailer em /libs)
function enviar_email(string $destinatario, string $nomeDestinatario, string $assunto, string $corpoTexto): bool {
    // Sem biblioteca ou sem credenciais preenchidas: não envia (o link continua disponível na Administração)
    if (!class_exists(PHPMailer::class) || SMTP_USUARIO === 'seuemail@gmail.com') {
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USUARIO;
        $mail->Password = SMTP_SENHA_APP;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->Timeout = 10; // não deixa a página travada se o Gmail não responder

        $mail->setFrom(SMTP_USUARIO, SMTP_REMETENTE_NOME);
        $mail->addAddress($destinatario, $nomeDestinatario);
        $mail->Subject = $assunto;
        $mail->Body = $corpoTexto;
        $mail->isHTML(false);

        return $mail->send();
    } catch (\Throwable $e) {
        return false;
    }
}

function iniciar_sessao(array $u): void {
    session_regenerate_id(true);
    $_SESSION['usuario'] = [
        'id' => $u['id'], 'nome' => $u['nome'], 'email' => $u['email'],
        'perfil' => $u['perfil'] ?? 'participante',
    ];
    db()->prepare('UPDATE usuarios SET ultimo_login = NOW() WHERE id = ?')->execute([$u['id']]);
}

// 'Hoje', 'Amanhã' ou 'Seg, 25/04', a partir de uma data (YYYY-MM-DD)
function data_relativa(string $data): string {
    $hoje = new DateTime('today');
    $d = new DateTime($data);
    $diferenca = (int)$hoje->diff($d)->format('%r%a');
    if ($diferenca === 0) return 'Hoje';
    if ($diferenca === 1) return 'Amanhã';
    $dias = ['Dom','Seg','Ter','Qua','Qui','Sex','Sáb'];
    return $dias[(int)$d->format('w')] . ', ' . $d->format('d/m');
}

// 'Hoje às 14:32' ou '25/04 às 14:32', a partir de um DATETIME
function registro_relativo(string $dataHora): string {
    $dt = new DateTime($dataHora);
    $hoje = (new DateTime('today'))->format('Y-m-d');
    $prefixo = $dt->format('Y-m-d') === $hoje ? 'Hoje' : $dt->format('d/m');
    return $prefixo . ' às ' . $dt->format('H:i');
}

function saudacao_horario(): string {
    $hora = (int)date('G');
    if ($hora < 12) return 'Bom dia';
    if ($hora < 18) return 'Boa tarde';
    return 'Boa noite';
}

function primeiro_nome(string $nome): string {
    return trim(explode(' ', trim($nome))[0]);
}

function perfil_rotulo(string $perfil): string {
    return match ($perfil) {
        'coordenador'    => 'Coordenador',
        'tecnico'        => 'Técnico',
        'administrador'  => 'Administrador',
        default          => 'Participante',
    };
}

// Cor de fundo do avatar, variando por usuário (só estética)
function avatar_cor(int $id): string {
    $cores = ['#2F6FED', '#7C5CFC', '#1E9E6B', '#E2A33D', '#E24C4C'];
    return $cores[$id % count($cores)];
}

// Cor pastel (fundo + texto) para os blocos da agenda semanal, variando por projeto/laboratório
function cor_atividade_pastel(int $id): array {
    $paleta = [
        ['fundo' => '#E3F3E8', 'texto' => '#1E7A43'],
        ['fundo' => '#E8ECFE', 'texto' => '#3D4FC7'],
        ['fundo' => '#FDF3DA', 'texto' => '#9A6B1E'],
        ['fundo' => '#FCE6EA', 'texto' => '#B23A5A'],
        ['fundo' => '#E6F6FB', 'texto' => '#1C8AA8'],
    ];
    return $paleta[$id % count($paleta)];
}