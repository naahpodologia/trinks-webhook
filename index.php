<?php
// Receptor do webhook do Trinks (Amazon SNS) para a Naah Podologia.
// Endpoint:  POST https://<subdominio>/webhook?token=<token>
// Saúde:     GET  https://<subdominio>/health
// Banco:     GET  https://<subdominio>/banco?token=<token>            (situação do banco)
//            GET  https://<subdominio>/banco/importar?token=<token>   (copia para o banco os eventos já guardados em arquivo)
// WhatsApp:  GET/POST https://<subdominio>/whatsapp   (webhook da Meta; só com o bloco whatsapp no config.php)
//            GET  https://<subdominio>/whatsapp/situacao?chave=<chave>  (contagens do dia, sem telefones)
// Resumo:    GET  https://<subdominio>/resumo?token=<token>          (refaz painel/resumo-trinks.json na hora)
// Clique:    POST https://<subdominio>/clique                        (o site grava o gclid do anúncio + a frase pronta aberta)
// Google Ads:GET  https://<subdominio>/conversoes.csv?chave=<chave>  (conversões off-line; também aceita usuário/senha HTTP,
//                                                                     com a chave como senha; /conversoes devolve só contagens)

declare(strict_types=1);
require_once __DIR__ . '/lib/Config.php';
require_once __DIR__ . '/lib/Receptor.php';

function responder(int $status, array $corpo): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE);
}

$cfg = Config::carregar(__DIR__);
const ARQUIVO_RESUMO = __DIR__ . '/painel/resumo-trinks.json';
const CONVERSOES_CHAVE_SHA256 = '868340ffba9ebbf6afe24ab0b4294bf3951893e4338927eecd819399e4e18572';

/** Refaz o resumo do painel (só números, sem dados pessoais). Nunca lança erro. */
function atualizarResumo(array $cfg, bool $forcar = false): ?array
{
    if (!Banco::configurado($cfg)) return null;
    if (!$forcar && is_file(ARQUIVO_RESUMO) && time() - (int)filemtime(ARQUIVO_RESUMO) < 3600) return null;
    try {
        require_once __DIR__ . '/lib/Resumo.php';
        $dados = new Armazenamento($cfg['pastaDados']);
        $pdo = (new Banco($cfg['banco'], $dados->pasta()))->pdo();
        $r = (new Resumo($pdo, $dados->pasta()))->gravar(ARQUIVO_RESUMO);
        return ['ok' => true, 'geradoEm' => $r['geradoEm'], 'semanas' => count($r['semanas']), 'dias' => count($r['dias'])];
    } catch (Throwable $e) {
        error_log('trinks-webhook resumo: ' . $e->getMessage());
        return ['ok' => false, 'erro' => GravadorBanco::resumirErro($e)];
    }
}
$caminho = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($caminho === '/health' && $metodo === 'GET') {
    try {
        new Armazenamento($cfg['pastaDados']);
        responder(200, ['ok' => true]);
    } catch (Throwable $e) {
        responder(500, ['ok' => false, 'erro' => 'pasta de dados indisponível']);
    }
    exit;
}

if (($caminho === '/banco' || $caminho === '/banco/importar') && $metodo === 'GET') {
    $token = (string)($cfg['token'] ?? '');
    if ($token === '' || !hash_equals($token, (string)($_GET['token'] ?? ''))) { responder(401, ['erro' => 'token inválido']); exit; }
    if (!Banco::configurado($cfg)) { responder(200, ['banco' => 'não configurado no config.php']); exit; }
    try {
        $dados = new Armazenamento($cfg['pastaDados']);
        $g = GravadorBanco::daConfig($cfg, $dados);
        if ($caminho === '/banco/importar') {
            @set_time_limit(300);
            $importados = $g->importar();
            $b = new Banco($cfg['banco'], $dados->pasta());
            $telefones = method_exists($b, 'repararTelefones') ? $b->repararTelefones() : null;
            responder(200, ['ok' => true, 'importados' => $importados, 'telefonesCorrigidos' => $telefones, 'pendentes' => $dados->quantidadePendentesBanco()]);
        } else {
            $g->reprocessarPendentes();
            $pdo = (new Banco($cfg['banco'], $dados->pasta()))->pdo();
            $contagem = [];
            foreach (['trinks_eventos', 'trinks_clientes', 'trinks_vendas', 'trinks_agendamentos', 'trinks_profissionais', 'trinks_estoque_movimentacoes'] as $t) {
                $contagem[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
            }
            responder(200, ['ok' => true, 'banco' => 'conectado', 'registros' => $contagem, 'pendentes' => $dados->quantidadePendentesBanco()]);
        }
    } catch (Throwable $e) {
        responder(500, ['ok' => false, 'banco' => 'erro', 'erro' => GravadorBanco::resumirErro($e)]);
    }
    exit;
}

if ($caminho === '/resumo' && $metodo === 'GET') {
    $token = (string)($cfg['token'] ?? '');
    if ($token === '' || !hash_equals($token, (string)($_GET['token'] ?? ''))) { responder(401, ['erro' => 'token inválido']); exit; }
    $r = atualizarResumo($cfg, true);
    responder($r === null ? 200 : ($r['ok'] ? 200 : 500), $r ?? ['resumo' => 'banco não configurado no config.php']);
    exit;
}

if ($caminho === '/clique') {
    // Vem do navegador (navigator.sendBeacon, texto simples): não precisa de CORS para gravar.
    header('Access-Control-Allow-Origin: https://naah.com.br');
    if ($metodo === 'OPTIONS') { http_response_code(204); exit; }
    if ($metodo !== 'POST') { responder(405, ['erro' => 'use POST']); exit; }
    require_once __DIR__ . '/lib/Conversoes.php';
    try {
        $corpo = file_get_contents('php://input', false, null, 0, 2048) ?: '';
        $ok = Conversoes::registrarClique(new Armazenamento($cfg['pastaDados']), $corpo);
        http_response_code($ok ? 204 : 400);
    } catch (Throwable $e) {
        error_log('trinks-webhook clique: ' . $e->getMessage());
        http_response_code(500);
    }
    exit;
}

if (($caminho === '/conversoes' || $caminho === '/conversoes.csv') && $metodo === 'GET') {
    // A chave fica com o dono; aqui só o sha256 dela (config.php pode trocar: 'conversoes' => ['chave' => ...]).
    $chave = (string)($cfg['conversoes']['chave'] ?? '');
    $hashChave = $chave !== '' ? hash('sha256', $chave) : (string)($cfg['conversoes']['chaveSha256'] ?? CONVERSOES_CHAVE_SHA256);
    $dada = (string)($_GET['chave'] ?? $_SERVER['PHP_AUTH_PW'] ?? '');
    if ($hashChave === '') { responder(404, ['erro' => 'não encontrado']); exit; }
    if (!hash_equals($hashChave, hash('sha256', $dada))) {
        header('WWW-Authenticate: Basic realm="conversoes"');
        responder(401, ['erro' => 'chave inválida']);
        exit;
    }
    // Garante que a versão nova do Conversoes.php vale logo depois de trocada (cache de código do PHP).
    if (function_exists('opcache_invalidate')) @opcache_invalidate(__DIR__ . '/lib/Conversoes.php', true);
    require_once __DIR__ . '/lib/Conversoes.php';
    try {
        $dados = new Armazenamento($cfg['pastaDados']);
        $pdo = Banco::configurado($cfg) ? (new Banco($cfg['banco'], $dados->pasta()))->pdo() : null;
        $r = (new Conversoes($pdo, $dados, (string)($cfg['conversoes']['nome'] ?? Conversoes::NOME_PADRAO)))->montar();
        if ($caminho === '/conversoes.csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('X-Robots-Tag: noindex');
            header('Cache-Control: no-store');
            echo Conversoes::csv($r['conversoes']);
        } else {
            $valor = array_sum(array_column($r['conversoes'], 'valor'));
            responder(200, ['ok' => true, 'contagem' => $r['contagem'], 'conversoes' => count($r['conversoes']), 'valor' => round($valor, 2)]);
        }
    } catch (Throwable $e) {
        error_log('trinks-webhook conversoes: ' . $e->getMessage());
        responder(500, ['erro' => 'erro interno']);
    }
    exit;
}

// Situação da coleta do WhatsApp: só contagens por dia (UTC), nunca telefone nem texto.
// GET /whatsapp/situacao?chave=<chave>  (a chave fica com o dono; aqui só o hash dela)
if ($caminho === '/whatsapp/situacao' && $metodo === 'GET') {
    $hashChave = 'a6497acf8a9eb44bf7257a117b9fc73ce44eaf684fc1211215b9176f711ee6b5';
    if (!hash_equals($hashChave, hash('sha256', (string)($_GET['chave'] ?? '')))) { responder(401, ['erro' => 'chave inválida']); exit; }
    try {
        $pasta = (new Armazenamento($cfg['pastaDados']))->pasta();
        $dias = [];
        $ultimoAviso = null;
        for ($i = 6; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', time() - $i * 86400);
            $r = ['avisos' => 0, 'mensagens' => 0, 'guardados' => 0, 'assinaturaInvalida' => 0, 'contatosNoArquivo' => 0];
            $log = $pasta . '/log/' . $d . '.jsonl';
            if (is_file($log)) {
                foreach (file($log) as $l) {
                    $j = json_decode($l, true);
                    if (!is_array($j)) continue;
                    $msg = (string)($j['msg'] ?? '');
                    if ($msg === 'whatsapp: aviso recebido') {
                        $r['avisos']++;
                        $r['mensagens'] += (int)($j['mensagens'] ?? 0);
                        $r['guardados'] += (int)($j['guardados'] ?? 0);
                        $ultimoAviso = $j['em'] ?? $ultimoAviso;
                    } elseif ($msg === 'whatsapp: assinatura inválida') {
                        $r['assinaturaInvalida']++;
                    }
                }
            }
            $arq = $pasta . '/whatsapp/' . $d . '.jsonl';
            if (is_file($arq)) $r['contatosNoArquivo'] = count(array_filter(file($arq), fn($l) => trim($l) !== ''));
            $dias[$d] = $r;
        }
        responder(200, ['ok' => true, 'ultimoAviso' => $ultimoAviso, 'dias' => $dias]);
    } catch (Throwable $e) {
        responder(500, ['ok' => false, 'erro' => 'falha ao ler']);
    }
    exit;
}

if ($caminho === '/whatsapp') {
    require_once __DIR__ . '/lib/WhatsAppMeta.php';
    try {
        $wa = new WhatsAppMeta((array)($cfg['whatsapp'] ?? []), new Armazenamento($cfg['pastaDados']));
        if (!$wa->configurado()) { responder(404, ['erro' => 'não encontrado']); exit; }
        if ($metodo === 'GET') {
            [$status, $texto] = $wa->verificar($_GET);
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            echo $texto;
            exit;
        }
        if ($metodo !== 'POST') { responder(405, ['erro' => 'use POST']); exit; }
        $corpo = file_get_contents('php://input', false, null, 0, 1024 * 1024) ?: '';
        [$status, $resposta] = $wa->processar($corpo, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null);
        responder($status, $resposta);
    } catch (Throwable $e) {
        error_log('trinks-webhook whatsapp: ' . $e->getMessage());
        responder(500, ['erro' => 'erro interno']);
    }
    exit;
}

if ($caminho !== rtrim($cfg['caminho'], '/')) { responder(404, ['erro' => 'não encontrado']); exit; }
if ($metodo !== 'POST') { responder(405, ['erro' => 'use POST']); exit; }

$corpo = file_get_contents('php://input', false, null, 0, 1024 * 1024) ?: '';

try {
    $dados = new Armazenamento($cfg['pastaDados']);
    $receptor = new Receptor($cfg, $dados);
    [$status, $resposta] = $receptor->processar(
        $corpo,
        $_SERVER['HTTP_X_AMZ_SNS_MESSAGE_TYPE'] ?? null,
        isset($_GET['token']) ? (string)$_GET['token'] : null,
        [
            'x-amz-sns-subscription-arn' => $_SERVER['HTTP_X_AMZ_SNS_SUBSCRIPTION_ARN'] ?? null,
            'x-amz-sns-rawdelivery' => $_SERVER['HTTP_X_AMZ_SNS_RAWDELIVERY'] ?? null,
            'user-agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]
    );
    responder($status, $resposta);
} catch (Throwable $e) {
    error_log('trinks-webhook: ' . $e->getMessage());
    responder(500, ['erro' => 'erro interno']);
}

// Depois de responder ao Trinks: refaz o resumo do painel, no máximo uma vez por hora.
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
atualizarResumo($cfg);
