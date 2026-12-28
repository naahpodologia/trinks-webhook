<?php
// Testes sem dependências. Rodar com:  php tests/rodar.php
declare(strict_types=1);
require_once __DIR__ . '/../lib/Receptor.php';

$falhas = 0; $total = 0;
function teste(string $nome, callable $f): void {
    global $falhas, $total; $total++;
    try { $f(); echo "ok   $nome\n"; }
    catch (Throwable $e) { $falhas++; echo "FALHA $nome: {$e->getMessage()}\n"; }
}
function igual($esperado, $obtido, string $msg = ''): void {
    if ($esperado !== $obtido) throw new Exception("$msg esperado " . var_export($esperado, true) . ', obtido ' . var_export($obtido, true));
}
function verdade($v, string $msg = 'esperado verdadeiro'): void { if (!$v) throw new Exception($msg); }

// ---- Chave de teste e mensagens assinadas como a AWS faria ----
$chave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$publica = openssl_pkey_get_details($chave)['key'];
const CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-teste.pem';
const TOPICO = 'arn:aws:sns:us-east-1:123456789012:trinks-webhook-teste';
$baixar = function (string $url) use ($publica) { if ($url !== CERT_URL) throw new Exception('url inesperada'); return $publica; };

function assinar(array $m, string $versao = '1'): array {
    global $chave;
    $m['SignatureVersion'] = $versao; $m['SigningCertURL'] = CERT_URL;
    openssl_sign(Sns::textoParaAssinar($m), $sig, $chave, $versao === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1);
    $m['Signature'] = base64_encode($sig);
    return $m;
}
function notificacao(array $payload): array {
    return assinar(['Type' => 'Notification', 'MessageId' => bin2hex(random_bytes(8)), 'TopicArn' => TOPICO,
        'Subject' => 'Trinks', 'Message' => json_encode($payload), 'Timestamp' => gmdate('c')]);
}
function confirmacao(): array {
    return assinar(['Type' => 'SubscriptionConfirmation', 'MessageId' => 'c-1', 'Token' => 'tk', 'TopicArn' => TOPICO,
        'Message' => 'You have chosen to subscribe...', 'Timestamp' => gmdate('c'),
        'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=' . TOPICO . '&Token=tk']);
}
function payload(string $arq): array { return json_decode(file_get_contents(__DIR__ . "/payloads/$arq"), true); }
function pastaTemp(): string { $d = sys_get_temp_dir() . '/trinks-' . bin2hex(random_bytes(4)); mkdir($d); return $d; }

function receptor(array $cfg = [], array $deps = []): array {
    global $baixar;
    $dados = new Armazenamento(pastaTemp());
    $recebidos = new ArrayObject();
    $r = new Receptor($cfg, $dados, $deps + [
        'verificar' => fn($m) => Sns::verificar($m, $baixar),
        'confirmar' => fn($m) => ['subscriptionArn' => 'arn:teste'],
        'aoReceber' => function ($ev) use ($recebidos) { $recebidos[] = $ev; },
    ]);
    return [$r, $dados, $recebidos];
}
$enviar = fn(Receptor $r, array $m, ?string $token = null) => $r->processar(json_encode($m), $m['Type'], $token);

// ---- SNS ----
teste('aceita assinatura válida (versões 1 e 2)', function () use ($baixar) {
    foreach (['1', '2'] as $v) {
        $m = assinar(['Type' => 'Notification', 'MessageId' => 'x', 'TopicArn' => TOPICO, 'Message' => '{}', 'Timestamp' => 't'], $v);
        igual([true, null], Sns::verificar($m, $baixar));
    }
});
teste('rejeita mensagem adulterada', function () use ($baixar) {
    $m = notificacao(['TipoDeEvento' => 1, 'Action' => 1, 'ValorDaCompra' => '10']);
    $m['Message'] = str_replace('"10"', '"99999"', $m['Message']);
    igual([false, 'assinatura inválida'], Sns::verificar($m, $baixar));
});
teste('rejeita certificado fora da AWS', function () use ($baixar) {
    $m = notificacao([]); $m['SigningCertURL'] = 'https://sns.us-east-1.amazonaws.com.atacante.com/c.pem';
    igual(false, Sns::verificar($m, $baixar)[0]);
});
teste('valida URLs da AWS SNS', function () {
    verdade(Sns::urlDaAws('https://sns.sa-east-1.amazonaws.com/x.pem', true));
    verdade(!Sns::urlDaAws('http://sns.sa-east-1.amazonaws.com/x.pem'));
    verdade(!Sns::urlDaAws('https://evil.com/sns.us-east-1.amazonaws.com'));
    verdade(!Sns::urlDaAws('https://sns.sa-east-1.amazonaws.com/x.txt', true));
    verdade(!Sns::urlDaAws('https://sns.sa-east-1.amazonaws.com:8443/x.pem', true));
});
teste('confirmação chama a SubscribeURL e lê o ARN', function () {
    $chamada = null;
    $r = Sns::confirmarInscricao(confirmacao(), function ($u) use (&$chamada) { $chamada = $u;
        return '<ConfirmSubscriptionResult><SubscriptionArn>arn:aws:sns:us-east-1:1:t:abc</SubscriptionArn></ConfirmSubscriptionResult>'; });
    verdade(str_starts_with($chamada, 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription'));
    igual('arn:aws:sns:us-east-1:1:t:abc', $r['subscriptionArn']);
});
teste('confirmação recusa SubscribeURL fora da AWS', function () {
    $m = confirmacao(); $m['SubscribeURL'] = 'https://atacante.com/x';
    try { Sns::confirmarInscricao($m, fn() => ''); throw new Exception('não recusou'); } catch (RuntimeException $e) {}
});

// ---- Eventos ----
teste('converte números no formato brasileiro', function () {
    igual(13.5, Eventos::numero('13,50')); igual(1234.56, Eventos::numero('1.234,56'));
    igual(10.0, Eventos::numero('10')); igual(80.0, Eventos::numero(80)); igual(null, Eventos::numero(''));
});
teste('fechamento de conta', function () {
    $ev = Eventos::ler(['MessageId' => 'm-1', 'Message' => json_encode(payload('01-fechamento-de-conta.json'))]);
    igual('fechamento-de-conta', $ev['evento']); igual('inclusao', $ev['acao']);
    igual(180.0, $ev['resumo']['valorDaCompra']); igual('servico', $ev['resumo']['itens'][0]['tipo']);
    igual('Visa', $ev['resumo']['formasPagamento'][0]['forma']); igual('m-1', $ev['idUnico']);
});
teste('inclusão de cliente', function () {
    $ev = Eventos::ler(['MessageId' => 'm', 'Message' => json_encode(payload('03-inclusao-de-cliente.json'))]);
    igual('Nova Cliente', $ev['resumo']['nome']); igual('Balcão', $ev['resumo']['origem']);
});
teste('estoque usa IdEvento como id único', function () {
    $ev = Eventos::ler(['MessageId' => 'm', 'Message' => json_encode(payload('14-movimentacao-de-estoque.json'))]);
    igual('3f1d2c4b-0000-4000-8000-000000000014', $ev['idUnico']);
    igual(13.5, $ev['resumo']['itens'][0]['custoTotal']); igual(1234.0, $ev['resumo']['itens'][0]['estoqueApos']);
});
teste('evento desconhecido não quebra', function () {
    $ev = Eventos::ler(['MessageId' => 'm', 'Message' => '{"TipoDeEvento":99,"Action":7,"X":1}']);
    igual(false, $ev['conhecido']); igual(1, $ev['payload']['X']);
});

// ---- Receptor ----
teste('confirma inscrição automaticamente', function () use ($enviar) {
    [$r, $d] = receptor();
    [$s, $b] = $enviar($r, confirmacao());
    igual(200, $s); igual(true, $b['confirmado']);
    verdade(str_contains(file_get_contents($d->pasta() . '/inscricoes.jsonl'), 'confirmada'));
});
teste('recebe e grava os 4 exemplos', function () use ($enviar) {
    [$r, $d, $rec] = receptor();
    foreach (glob(__DIR__ . '/payloads/*.json') as $arq) {
        [$s, $b] = $enviar($r, notificacao(json_decode(file_get_contents($arq), true)));
        igual(200, $s, basename($arq)); igual(true, $b['ok'], basename($arq));
    }
    igual(4, count($rec));
    $arqs = array_map('basename', glob($d->pasta() . '/eventos/' . gmdate('Y-m-d') . '/*.jsonl')); sort($arqs);
    igual(['fechamento-de-conta.jsonl', 'inclusao-de-agendamento.jsonl', 'inclusao-de-cliente.jsonl', 'movimentacao-de-estoque.jsonl'], $arqs);
});
teste('ignora duplicados', function () use ($enviar) {
    [$r, , $rec] = receptor();
    $m = notificacao(['TipoDeEvento' => 3, 'Action' => 1]);
    $enviar($r, $m); [, $b] = $enviar($r, $m);
    igual(true, $b['duplicado']); igual(1, count($rec));
});
teste('assinatura inválida dá 403', function () use ($enviar) {
    [$r, , $rec] = receptor();
    $m = notificacao(['TipoDeEvento' => 1, 'Action' => 1]); $m['Message'] = '{"TipoDeEvento":1,"Action":3}';
    igual(403, $enviar($r, $m)[0]); igual(0, count($rec));
});
teste('exige token quando configurado', function () use ($enviar) {
    [$r] = receptor(['token' => 'segredo']);
    $m = notificacao(['TipoDeEvento' => 3, 'Action' => 1]);
    igual(401, $enviar($r, $m)[0]); igual(401, $enviar($r, $m, 'errado')[0]); igual(200, $enviar($r, $m, 'segredo')[0]);
});
teste('filtra TopicArn quando configurado', function () use ($enviar) {
    [$r] = receptor(['topicos' => ['arn:aws:sns:us-east-1:1:outro']]);
    igual(403, $enviar($r, notificacao(['TipoDeEvento' => 3, 'Action' => 1]))[0]);
});
teste('falha ao processar dá 500 e permite reenvio', function () use ($enviar) {
    $falhar = true;
    [$r] = receptor([], ['aoReceber' => function () use (&$falhar) { if ($falhar) throw new Exception('fora do ar'); }]);
    $m = notificacao(['TipoDeEvento' => 1, 'Action' => 1]);
    igual(500, $enviar($r, $m)[0]); $falhar = false; igual(200, $enviar($r, $m)[0]);
});
teste('Message ilegível responde 200 sem quebrar', function () use ($enviar) {
    [$r] = receptor();
    $m = assinar(['Type' => 'Notification', 'MessageId' => 'z', 'TopicArn' => TOPICO, 'Message' => 'não é json', 'Timestamp' => 't']);
    [$s, $b] = $enviar($r, $m); igual(200, $s); igual(false, $b['ok']);
});

// ---- Repasse (ex.: Retorne) ----
teste('sem repassarPara nada é repassado', function () use ($enviar) {
    $chamadas = 0;
    [$r] = receptor([], ['enviar' => function () use (&$chamadas) { $chamadas++; return 200; }]);
    igual(200, $enviar($r, notificacao(['TipoDeEvento' => 3, 'Action' => 1]))[0]); igual(0, $chamadas);
});
teste('repassa a mensagem idêntica, com a assinatura original válida', function () use ($baixar) {
    $recebido = null;
    [$r] = receptor(['repassarPara' => ['https://retorne.exemplo/webhook']], ['enviar' => function ($url, $corpo, $h) use (&$recebido) {
        $recebido = [$url, $corpo, $h]; return 200; }]);
    $m = notificacao(payload('01-fechamento-de-conta.json'));
    $corpo = json_encode($m);
    [$s] = $r->processar($corpo, 'Notification', null, ['x-amz-sns-subscription-arn' => 'arn:sub', 'user-agent' => 'Amazon Simple Notification Service Agent']);
    igual(200, $s);
    igual('https://retorne.exemplo/webhook', $recebido[0]);
    igual($corpo, $recebido[1], 'corpo alterado');
    igual('Notification', $recebido[2]['x-amz-sns-message-type']);
    igual($m['MessageId'], $recebido[2]['x-amz-sns-message-id']);
    igual('arn:sub', $recebido[2]['x-amz-sns-subscription-arn']);
    igual([true, null], Sns::verificar(json_decode($recebido[1], true), $baixar), 'assinatura não confere no destino');
});
teste('não repassa confirmação de inscrição', function () use ($enviar) {
    $chamadas = 0;
    [$r] = receptor(['repassarPara' => 'https://retorne.exemplo/w'], ['enviar' => function () use (&$chamadas) { $chamadas++; return 200; }]);
    igual(200, $enviar($r, confirmacao())[0]); igual(0, $chamadas);
});
teste('Retorne fora do ar: 500, e no reenvio repassa sem duplicar do nosso lado', function () use ($enviar) {
    $status = 503; $chamadas = 0;
    [$r, , $rec] = receptor(['repassarPara' => ['https://retorne.exemplo/w']], ['enviar' => function () use (&$status, &$chamadas) { $chamadas++; return $status; }]);
    $m = notificacao(['TipoDeEvento' => 11, 'Action' => 1]);
    igual(500, $enviar($r, $m)[0]);
    $status = 200;
    [$s, $b] = $enviar($r, $m);
    igual(200, $s); igual(true, $b['duplicado'] ?? false); igual(1, count($rec)); igual(2, $chamadas);
    $enviar($r, $m); igual(2, $chamadas, 'repassou duas vezes a mesma mensagem');
});
teste('repasse só conta como entregue com 200 (201, 204, 302 são reenviados)', function () use ($enviar) {
    foreach ([201, 204, 302, 400] as $cod) {
        [$r] = receptor(['repassarPara' => ['https://retorne.exemplo/w']], ['enviar' => fn() => $cod]);
        igual(500, $enviar($r, notificacao(['TipoDeEvento' => 3, 'Action' => 1]))[0], "status $cod");
    }
});
teste('erro de rede no repasse também dá 500', function () use ($enviar) {
    [$r] = receptor(['repassarPara' => ['https://retorne.exemplo/w']], ['enviar' => function () { throw new RuntimeException('timeout'); }]);
    igual(500, $enviar($r, notificacao(['TipoDeEvento' => 3, 'Action' => 1]))[0]);
});
teste('repassa mesmo evento que não conseguimos ler', function () {
    $chamadas = 0;
    [$r] = receptor(['repassarPara' => ['https://retorne.exemplo/w']], ['enviar' => function () use (&$chamadas) { $chamadas++; return 200; }]);
    $m = assinar(['Type' => 'Notification', 'MessageId' => 'q', 'TopicArn' => TOPICO, 'Message' => 'formato novo', 'Timestamp' => 't']);
    igual(200, $r->processar(json_encode($m), 'Notification', null)[0]); igual(1, $chamadas);
});
teste('ignora destino que não é https', function () use ($enviar) {
    $chamadas = 0;
    [$r] = receptor(['repassarPara' => ['http://inseguro.exemplo/w']], ['enviar' => function () use (&$chamadas) { $chamadas++; return 200; }]);
    $enviar($r, notificacao(['TipoDeEvento' => 3, 'Action' => 1])); igual(0, $chamadas);
});
teste('mensagem com assinatura inválida não é repassada', function () use ($enviar) {
    $chamadas = 0;
    [$r] = receptor(['repassarPara' => ['https://retorne.exemplo/w']], ['enviar' => function () use (&$chamadas) { $chamadas++; return 200; }]);
    $m = notificacao(['TipoDeEvento' => 1, 'Action' => 1]); $m['Message'] = '{}';
    igual(403, $enviar($r, $m)[0]); igual(0, $chamadas);
});

// ---- Banco MySQL ----
// Rodam só com um MySQL de teste:  TRINKS_TESTE_MYSQL="localhost;banco;usuario;senha" php tests/rodar.php
$mysql = getenv('TRINKS_TESTE_MYSQL') ?: '';
if ($mysql === '') {
    echo "--   testes de banco pulados (defina TRINKS_TESTE_MYSQL)\n";
} else {
    [$h, $n, $u, $sn] = explode(';', $mysql) + [null, null, null, ''];
    $cfgBanco = ['host' => $h, 'nome' => $n, 'usuario' => $u, 'senha' => $sn];
    $limpar = function () use ($cfgBanco) {
        $pdo = (new Banco($cfgBanco))->pdo();
        foreach ($pdo->query("SHOW TABLES LIKE 'trinks\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $t) $pdo->exec("DROP TABLE $t");
    };
    $q = fn(string $sql) => (new Banco($cfgBanco))->pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    teste('banco: grava os 4 exemplos nas tabelas organizadas', function () use ($enviar, $cfgBanco, $limpar, $q) {
        $limpar();
        $d = new Armazenamento(pastaTemp());
        $r = new Receptor(['aceitarSemAssinatura' => true, 'banco' => $cfgBanco], $d);
        foreach (glob(__DIR__ . '/payloads/*.json') as $arq) igual(200, $enviar($r, notificacao(payload(basename($arq))))[0]);
        igual(4, count($q('SELECT * FROM trinks_eventos')));
        $v = $q('SELECT * FROM trinks_vendas')[0];
        igual('180.00', $v['valor_compra']); igual('2026-11-24 10:15:15', $v['data_fechamento']); igual('Cliente Exemplo', $v['cliente_nome']);
        igual(2, count($q('SELECT * FROM trinks_venda_itens WHERE id_transacao = 778899')));
        igual('Visa', $q('SELECT forma_pagamento FROM trinks_venda_pagamentos')[0]['forma_pagamento']);
        $c = $q('SELECT * FROM trinks_clientes ORDER BY id_cliente_estabelecimento');
        igual(2, count($c)); igual('São Paulo', $c[0]['cidade']); igual('Google', $c[1]['como_nos_conheceu']); igual('(11) 91111-1111', $c[1]['telefone']);
        $e = $q('SELECT * FROM trinks_estoque_movimentacoes')[0];
        igual('-1.000', $e['quantidade']); igual('1234.000', $e['estoque_apos']); igual('13.50', $e['custo_total']); igual('445566', (string)$e['id_agendamento']);
        $a = $q('SELECT * FROM trinks_agendamentos')[0];
        igual('2026-11-28 14:00:00', $a['inicio']); igual('Agendado', $a['status']);
        igual('Cliente Exemplo', json_decode($q("SELECT payload FROM trinks_eventos WHERE evento = 'fechamento-de-conta'")[0]['payload'], true)['NomeDoCliente']);
    });
    teste('banco: reenvio e alterações não duplicam; vazio não apaga', function () use ($cfgBanco, $limpar, $q) {
        $limpar();
        $b = new Banco($cfgBanco);
        $ev = Eventos::ler(['MessageId' => 'a1', 'Message' => json_encode(payload('01-fechamento-de-conta.json'))]);
        $b->gravar($ev); $b->gravar($ev);
        igual(1, count($q('SELECT * FROM trinks_eventos'))); igual(2, count($q('SELECT * FROM trinks_venda_itens')));
        $alt = payload('03-inclusao-de-cliente.json'); $alt['TipoDeEvento'] = 4; $alt['Action'] = 2;
        $alt['IdDoClienteNoEstabelecimento'] = 5501; $alt['Email'] = ''; $alt['Nome'] = 'Nome Novo';
        $b->gravar(Eventos::ler(['MessageId' => 'a2', 'Message' => json_encode($alt)]));
        $c = $q('SELECT * FROM trinks_clientes WHERE id_cliente_estabelecimento = 5501')[0];
        igual('Nome Novo', $c['nome']); igual('cliente@exemplo.com', $c['email'], 'e-mail vazio apagou o antigo');
    });
    teste('banco: estorno marca a venda', function () use ($cfgBanco, $limpar, $q) {
        $limpar();
        $b = new Banco($cfgBanco);
        $b->gravar(Eventos::ler(['MessageId' => 'f', 'Message' => json_encode(payload('01-fechamento-de-conta.json'))]));
        $b->gravar(Eventos::ler(['MessageId' => 'e', 'Message' => json_encode(['TipoDeEvento' => 2, 'Action' => 9, 'IdDaTransacao' => 778899, 'DataDoEstorno' => '2026-11-25 09:00:00'])]));
        $v = $q('SELECT * FROM trinks_vendas')[0];
        igual(1, (int)$v['estornada']); igual('2026-11-25 09:00:00', $v['data_estorno']); igual('180.00', $v['valor_compra']);
    });
    teste('banco fora do ar: responde 200, repassa ao Retorne e grava depois', function () use ($enviar, $cfgBanco, $limpar, $q) {
        $limpar();
        $d = new Armazenamento(pastaTemp());
        $repasses = 0;
        $ruim = new Receptor(['aceitarSemAssinatura' => true, 'repassarPara' => ['https://retorne.exemplo/w'],
            'banco' => ['host' => '127.0.0.1', 'nome' => 'nao_existe', 'usuario' => 'x', 'senha' => 'errada']], $d,
            ['enviar' => function () use (&$repasses) { $repasses++; return 200; }]);
        $t0 = microtime(true);
        [$s, $b] = $enviar($ruim, notificacao(payload('03-inclusao-de-cliente.json')));
        igual(200, $s); igual(true, $b['ok']); igual(1, $repasses);
        verdade(microtime(true) - $t0 < 5, 'demorou demais com o banco fora do ar');
        igual(1, $d->quantidadePendentesBanco());
        // O banco volta: o próximo evento grava ele e o pendente
        $bom = new Receptor(['aceitarSemAssinatura' => true, 'banco' => $cfgBanco], $d);
        igual(200, $enviar($bom, notificacao(payload('01-fechamento-de-conta.json')))[0]);
        igual(0, $d->quantidadePendentesBanco()); igual(2, count($q('SELECT * FROM trinks_eventos')));
    });
    teste('banco: importar copia eventos antigos dos arquivos, sem duplicar', function () use ($enviar, $cfgBanco, $limpar, $q) {
        $limpar();
        $d = new Armazenamento(pastaTemp());
        $semBanco = new Receptor(['aceitarSemAssinatura' => true], $d);
        foreach (glob(__DIR__ . '/payloads/*.json') as $arq) $enviar($semBanco, notificacao(payload(basename($arq))));
        $g = GravadorBanco::daConfig(['banco' => $cfgBanco], $d);
        igual(4, $g->importar()['eventos']); $g->importar();
        igual(4, count($q('SELECT * FROM trinks_eventos'))); igual(1, count($q('SELECT * FROM trinks_vendas')));
    });
}


// ---- WhatsApp (Meta) ----
require_once __DIR__ . '/../lib/WhatsAppMeta.php';
function avisoWhatsApp(string $texto, string $id = 'wamid.1'): array {
    return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '552120519674', 'phone_number_id' => '1'],
        'contacts' => [['profile' => ['name' => 'Fulana'], 'wa_id' => '5521999998888']],
        'messages' => [['from' => '5521999998888', 'id' => $id, 'timestamp' => '1795833600', 'type' => 'text', 'text' => ['body' => $texto]]],
    ]]]]]];
}
teste('whatsapp: lê código curto e frase pronta', function () {
    igual('A7K3', WhatsAppMeta::codigo('Olá! Quero uma avaliação da minha unha (A7K3)'));
    igual('A7K3', WhatsAppMeta::codigo('ola (a7k3)'));
    igual(null, WhatsAppMeta::codigo('Oi (AI10)'), 'caracteres ambíguos');
    igual(null, WhatsAppMeta::codigo('Oi, tudo bem?'));
    verdade(WhatsAppMeta::frasePronta('Olá!  Quero marcar uma avaliação dos meus pés'));
    verdade(!WhatsAppMeta::frasePronta('Oi, quanto custa?'));
});
teste('whatsapp: guarda só contato de anúncio, sem o texto', function () {
    $c = WhatsAppMeta::contatos(avisoWhatsApp('Olá! Quero uma avaliação de micose (B2C4)'));
    igual(1, count($c));
    igual('+5521999998888', $c[0]['telefone']);
    igual('B2C4', $c[0]['codigo']);
    igual(true, $c[0]['frasePronta']);
    igual('2026-11-27 23:40:00-03:00', $c[0]['recebidoEm']);
    verdade(!str_contains(json_encode($c, JSON_UNESCAPED_UNICODE), 'avaliação'), 'texto da mensagem foi guardado');
    igual('micose', $c[0]['assunto']);
    igual([], WhatsAppMeta::contatos(avisoWhatsApp('Bom dia, meu pé está doendo')));
});
teste('whatsapp: campanha e assunto pela frase do site', function () {
    $o = fn($x) => ($r = WhatsAppMeta::origem($x)) === null ? null : [$r['campanha'], $r['assunto']];
    igual(['local', 'geral'], $o('Olá! Quero marcar uma avaliação.'));
    igual(['local', 'unha'], $o('Olá! Quero marcar uma avaliação da minha unha.'));
    igual(['local', 'micose'], $o('Olá! Quero marcar uma avaliação de micose.'));
    igual(['local', 'infantil'], $o('Olá! Quero marcar uma avaliação para meu filho.'));
    igual(['local', 'calos_pes'], $o('Olá! Quero marcar uma avaliação dos meus pés.'));
    igual(['abc', 'geral'], $o('Olá! Quero uma avaliação.'));
    igual(['abc', 'podologia'], $o('Olá! Quero uma avaliação de podologia.'));
    igual(['abc', 'spa_pes'], $o('Olá! Quero uma avaliação e um spa dos pés.'));
    igual(['abc', 'domiciliar'], $o('Olá! Quero uma avaliação em casa. Meu bairro é: Botafogo'));
    igual(['abc', 'laranjeiras'], $o('Olá! Quero uma avaliação em Laranjeiras.'));
    igual(['abc', 'catete'], $o('Olá! Quero uma avaliação no Catete.'));
    igual(['abc', 'flamengo'], $o('Olá! Quero uma avaliação no Flamengo.'));
    igual(['abc', 'perto'], $o('Olá! Quero uma avaliação aqui perto.'));
    igual(['sem_campanha', 'unha'], $o('Olá! Quero fazer uma avaliação da minha unha.'));
    igual(['estrangeiros', 'geral'], $o("Hello! I'd like to book an assessment."));
    igual(['estrangeiros', 'geral'], $o('Hello! I’d like to book an assessment. Service: Naah Relax.'));
    igual(['estrangeiros', 'geral'], $o('¡Hola! Quiero reservar una evaluación.'));
    igual(['abc', 'outro'], $o('Olá! Quero uma avaliação pra amanhã'));
    igual(null, $o('Olá! Vim pelo site da Naah e gostaria de agendar.'));
    igual('Naah Relax', WhatsAppMeta::origem('Olá! Quero uma avaliação de podologia. Serviço: Naah Relax.')['servico']);
    igual('pt', WhatsAppMeta::origem('Olá! Quero uma avaliação.')['idioma']);
    igual('es', WhatsAppMeta::origem('¡Hola! Quiero reservar una evaluación.')['idioma']);
    $c = WhatsAppMeta::contatos(avisoWhatsApp('Olá! Quero marcar uma avaliação de micose.'));
    igual(['local', 'micose', null, 'pt'], [$c[0]['campanha'], $c[0]['assunto'], $c[0]['servico'], $c[0]['idioma']]);
});
teste('whatsapp: faixa de recesso e botões próprios contam como site', function () {
    $o = fn($x) => WhatsAppMeta::origemContato($x);
    igual('site', $o('Olá! Vi o aviso de recesso no site e gostaria de agendar para segunda-feira, dia 28.'));
    igual('site', $o('Hello! I saw the holiday notice on the website and would like to book for Monday, Jan 4.'));
    igual('site', $o('¡Hola! Vi el aviso de cierre en el sitio y me gustaría reservar para el lunes 28.'));
    igual('site', $o("Bonjour ! J'ai vu l'avis de fermeture sur le site et j'aimerais réserver pour lundi 28."));
    igual('site', $o('Hallo! Ich habe den Hinweis auf der Website gesehen und möchte für Montag, den 28., buchen.'));
    igual('site', $o('Olá! Moro em Laranjeiras e gostaria de agendar.'));
    igual('site_blog', $o('Olá! Vim pelo blog da Naah e gostaria de uma avaliação gratuita.'));
    igual('anuncio', $o("Hello! I'd like to book an assessment."));
    igual(null, $o('Olá! Moro longe, vocês atendem hoje?'));
});
teste('whatsapp: verificação do webhook', function () {
    $wa = new WhatsAppMeta(['verifyToken' => 'vt', 'appSecret' => 's'], new Armazenamento(pastaTemp()));
    igual([200, '123'], $wa->verificar(['hub_mode' => 'subscribe', 'hub_verify_token' => 'vt', 'hub_challenge' => '123']));
    igual(403, $wa->verificar(['hub_mode' => 'subscribe', 'hub_verify_token' => 'x', 'hub_challenge' => '123'])[0]);
});
teste('whatsapp: confere assinatura e não duplica reenvio', function () {
    $dados = new Armazenamento($pasta = pastaTemp());
    $wa = new WhatsAppMeta(['verifyToken' => 'vt', 'appSecret' => 'segredo'], $dados);
    $corpo = json_encode(avisoWhatsApp('Olá! Quero uma avaliação (A7K3)'));
    igual(403, $wa->processar($corpo, 'sha256=errada')[0]);
    $sig = 'sha256=' . hash_hmac('sha256', $corpo, 'segredo');
    igual([200, ['ok' => true, 'guardados' => 1]], $wa->processar($corpo, $sig));
    $wa->processar($corpo, $sig);
    $linhas = file(glob("$pasta/whatsapp/*.jsonl")[0]);
    igual(1, count($linhas), 'reenvio duplicou');
});

// ---- Resumo do painel (SQLite no lugar do MySQL) ----
require_once __DIR__ . '/../lib/Resumo.php';
function bancoResumo(): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE trinks_vendas (id_transacao INTEGER PRIMARY KEY, data_fechamento TEXT, id_cliente_estabelecimento INTEGER,
        total_recebido REAL, total_servicos REAL, total_produtos REAL, total_descontos REAL, estornada INTEGER DEFAULT 0)");
    $pdo->exec("CREATE TABLE trinks_venda_itens (id_transacao INTEGER, ordem INTEGER, tipo TEXT, nome TEXT, quantidade REAL, total REAL)");
    $pdo->exec("CREATE TABLE trinks_clientes (id_cliente_estabelecimento INTEGER PRIMARY KEY, data_cadastro TEXT, origem TEXT,
        como_nos_conheceu TEXT, telefone TEXT, telefones TEXT, nome TEXT)");
    $pdo->exec("CREATE TABLE trinks_agendamentos (id_agendamento INTEGER PRIMARY KEY, inicio TEXT, status TEXT,
        id_cliente_estabelecimento INTEGER, ultimo_payload TEXT, excluido INTEGER DEFAULT 0)");
    // Cliente antigo (1) e cliente novo (2, cadastrado 02/12, veio pelo anúncio)
    $pdo->exec("INSERT INTO trinks_clientes VALUES (1,'2024-03-01 10:00:00','Balcão',NULL,'(21) 98888-1111','(21) 98888-1111','Maria Antiga'),
        (2,'2026-12-02 09:00:00','Web','Internet','21 99999-1234','21 99999-1234','Joana Nova')");
    $pdo->exec("INSERT INTO trinks_vendas VALUES (10,'2026-12-01 11:00:00',1,150,150,0,0,0),(11,'2026-12-03 15:00:00',2,140,130,10,0,0),
        (12,'2026-12-03 16:00:00',1,99,99,0,0,1),(13,'2026-12-08 10:00:00',2,140,140,0,0,0)");
    $pdo->exec("INSERT INTO trinks_venda_itens VALUES (10,1,'servico','Podologia',1,150),(11,1,'servico','Podologia',1,130),(11,2,'produto','Creme',1,10),(13,1,'servico','Podologia',1,140)");
    $pdo->exec("INSERT INTO trinks_agendamentos VALUES (100,NULL,NULL,1,'{\"DataHoraInicioDoAgendamento\":\"2026-12-09T10:00:00\",\"PrecoDoServicoNoAgendamento\":\"140,00\"}',0),
        (101,NULL,'Cancelado',2,'{\"DataHoraInicioDoAgendamento\":\"2026-12-09T11:00:00\"}',0),
        (102,NULL,NULL,2,'{\"DataHoraInicioDoAgendamento\":\"2026-12-01T11:00:00\"}',0)");
    return $pdo;
}

teste('resumo: semanas de quinta a quarta e telefones', function () {
    igual('2026-12-03', Resumo::semana('2026-12-03'));
    igual('2026-12-03', Resumo::semana('2026-12-09'));
    igual('2026-11-26', Resumo::semana('2026-12-02'));
    igual(Resumo::chaveTelefone('+5521999991234'), Resumo::chaveTelefone('(21) 99999-1234'));
    igual(Resumo::chaveTelefone('+552199991234'), Resumo::chaveTelefone('21 99999-1234'), 'com e sem o 9');
    igual('', Resumo::chaveTelefone('1234'));
});

teste('resumo: vendas, clientes novos, contato de anúncio e agenda, sem dados pessoais', function () {
    $dados = pastaTemp(); mkdir("$dados/whatsapp");
    file_put_contents("$dados/whatsapp/2026-12-01.jsonl", json_encode(['telefone' => '+5521999991234', 'recebidoEm' => '2026-12-01 20:00:00-03:00', 'frasePronta' => true]) . "\n"
        . json_encode(['telefone' => '+5521999991234', 'recebidoEm' => '2026-12-01 20:05:00-03:00', 'frasePronta' => true]) . "\n"
        . json_encode(['telefone' => '+5521977770000', 'recebidoEm' => '2026-12-01 21:00:00-03:00', 'codigo' => 'A7K3']) . "\n");
    $arq = "$dados/painel/resumo-trinks.json";
    $r = (new Resumo(bancoResumo(), $dados))->gravar($arq, '2026-12-08');
    $porDia = array_column($r['dias'], null, 'data');
    igual(1, $porDia['2026-12-03']['vendas'], 'estorno fora');
    igual(140.0, $porDia['2026-12-03']['recebido']);
    igual(1, $porDia['2026-12-02']['clientesNovosCadastrados']);
    igual(1, $porDia['2026-12-03']['clientesNovosAtendidos']);
    igual(140.0, $porDia['2026-12-03']['recebidoClientesNovos']);
    igual(0, $porDia['2026-12-08']['clientesNovosAtendidos'], '2ª visita não conta como nova');
    igual(2, $porDia['2026-12-01']['contatosAnuncioWhatsApp'], 'um por telefone por dia');
    igual(1, $porDia['2026-12-01']['contatosAnuncioViraramCliente']);
    $semanas = array_column($r['semanas'], null, 'inicio');
    $sem = $semanas['2026-12-03'];
    igual('2026-12-09', $sem['fim']);
    igual(2, $sem['vendas']); igual(280.0, $sem['recebido']); igual(1, $sem['clientesAtendidos']); igual(140.0, $sem['ticketMedio']);
    igual(1, $semanas['2026-11-26']['origemClientesNovos']['comoNosConheceu']['Internet']);
    igual('Podologia', $sem['itensMaisVendidos'][0]['nome']);
    igual(1, count($r['agenda']['porDia']), 'cancelado e passado fora');
    igual(140.0, $r['agenda']['porDia'][0]['valorTabela']);
    $txt = file_get_contents($arq);
    foreach (['Joana', 'Maria', '99999', '98888', '77770000'] as $pessoal) verdade(!str_contains($txt, $pessoal), "dado pessoal no resumo: $pessoal");
});

// ---- Conversões off-line para o Google Ads ----
require_once __DIR__ . '/../lib/Conversoes.php';

teste('Telefones: formatos do Trinks', function () {
    igual(['(21) 99999-1234'], Telefones::extrair('(21) 99999-1234'));
    igual(['(21) 99999-1234'], Telefones::extrair(['(21) 99999-1234', '']));
    igual(['(21) 99999-1234'], Telefones::extrair([['DDD' => '21', 'Numero' => '99999-1234']]));
    igual(['(21) 99999-1234'], Telefones::extrair([['Numero' => '(21) 99999-1234']]));
    igual([], Telefones::extrair(null));
    igual('2199991234', Telefones::chave('+5521999991234'));
    igual('2199991234', Telefones::chave('(21) 99999-1234'));
});

teste('Conversões: clique + mensagem + venda viram uma linha de CSV', function () {
    $dados = new Armazenamento(pastaTemp());
    $gclid = 'Cj0KCQiA_teste-gclid_1234567890';
    // clique gravado pelo site
    verdade(Conversoes::registrarClique($dados, json_encode(['c' => 'A7K3', 'g' => $gclid, 'camp' => 'local', 'p' => '/unha-encravada/'])));
    verdade(!Conversoes::registrarClique($dados, json_encode(['c' => 'A7K3'])), 'sem gclid não grava');
    verdade(!Conversoes::registrarClique($dados, json_encode(['c' => 'IIII', 'g' => $gclid])), 'código fora do alfabeto');
    // a hora do clique é "agora": move para 10/12 10:00
    $arq = glob($dados->pasta() . '/cliques/*.jsonl')[0];
    $c = json_decode(trim(file_get_contents($arq)), true); $c['em'] = '2026-12-10 10:00:00-03:00';
    file_put_contents($arq, json_encode($c) . "\n");
    // mensagem no WhatsApp 2 minutos depois, com o código
    $dados->salvarWhatsApp(['idMensagem' => 'w1', 'telefone' => '+5521999991234', 'recebidoEm' => '2026-12-10 10:02:00-03:00', 'codigo' => 'A7K3']);
    $dados->salvarWhatsApp(['idMensagem' => 'w2', 'telefone' => '+5521988880000', 'recebidoEm' => '2026-12-10 11:00:00-03:00', 'codigo' => null, 'frasePronta' => true]);

    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE trinks_eventos (tipo_de_evento INT, payload TEXT, recebido_em TEXT)');
    $pdo->exec('CREATE TABLE trinks_vendas (id_cliente_estabelecimento INT, data_fechamento TEXT, total_recebido REAL, estornada INT)');
    $ev = $pdo->prepare('INSERT INTO trinks_eventos VALUES (?, ?, ?)');
    $ev->execute([3, json_encode(['IdDoClienteNoEstabelecimento' => 77, 'Telefone' => [['DDD' => '21', 'Numero' => '99999-1234']]]), '2026-12-10 11:00:00']);
    $vd = $pdo->prepare('INSERT INTO trinks_vendas VALUES (?, ?, ?, ?)');
    $vd->execute([77, '2026-12-09 09:00:00', 50, 0]);   // antes da mensagem: não conta
    $vd->execute([77, '2026-12-12 15:30:00', 0, 0]);    // avaliação gratuita: não conta
    $vd->execute([77, '2026-12-15 16:00:00', 180, 1]);  // estornada: não conta
    $vd->execute([77, '2026-12-16 17:20:00', 150, 0]);  // esta conta
    $vd->execute([77, '2026-12-20 10:00:00', 90, 0]);   // segunda venda: não conta

    $r = (new Conversoes($pdo, $dados))->montar(new DateTimeImmutable('2026-12-20 12:00:00', new DateTimeZone('America/Sao_Paulo')));
    igual(1, count($r['conversoes']));
    igual('2026-12-16 17:20:00-03:00', $r['conversoes'][0]['hora']);
    igual(150.0, $r['conversoes'][0]['valor']);
    igual(1, $r['contagem']['mensagensComCodigo']);
    $csv = Conversoes::csv($r['conversoes']);
    verdade(str_contains($csv, "$gclid,,\"Cliente atendida\",2026-12-16 17:20:00-03:00,150.00,BRL"), $csv);
    verdade(!str_contains($csv, '9999'), 'telefone não pode ir no CSV');

    // depois de 90 dias do clique o Google não aceita mais
    $r = (new Conversoes($pdo, $dados))->montar(new DateTimeImmutable('2027-03-20 12:00:00', new DateTimeZone('America/Sao_Paulo')));
    igual(0, count($r['conversoes']));
    igual(1, $r['contagem']['foraDoPrazoDoGoogle']);
});

// ---- HTTP de verdade (php -S) com o index.php ----
teste('Conversões: toque no site sem código na mensagem', function () {
    $dados = new Armazenamento(pastaTemp());
    $tz = new DateTimeZone('America/Sao_Paulo');
    $T = "Olá! Quero marcar uma avaliação da minha unha.";
    $g = fn($n) => "Cj0KCQiA_teste-toque_$n";
    verdade(Conversoes::registrarClique($dados, json_encode(['g' => $g('x'), 't' => $T, 'p' => '/unha-encravada/'])));
    verdade(!Conversoes::registrarClique($dados, json_encode(['g' => $g('x')])), 'sem código e sem frase');
    verdade(!Conversoes::registrarClique($dados, json_encode(['g' => $g('x'), 't' => 'Oi, tudo bem?'])), 'texto que não é frase de anúncio');
    verdade(!Conversoes::registrarClique($dados, json_encode(['t' => $T])), 'sem gclid');
    verdade(!Conversoes::registrarClique($dados, json_encode(['g' => $g('x'), 't' => ['a']])), 'frase inválida');
    $arq = glob($dados->pasta() . '/cliques/*.jsonl')[0];
    $c = json_decode(trim(file_get_contents($arq)), true);
    igual('local', $c['frase']['campanha']); igual('unha', $c['frase']['assunto']);
    verdade(!str_contains(file_get_contents($arq), 'Quero'), 'o texto não é guardado');
    unlink($arq);

    $unha = WhatsAppMeta::origem($T); $abc = WhatsAppMeta::origem('Olá! Quero uma avaliação.');
    $toque = fn($id, $hora, $f) => $dados->salvarClique(['em' => "2026-12-27 $hora-03:00", 'codigo' => '', 'gclid' => $id, 'frase' => $f]);
    $n = 0;
    $msg = function ($tel, $hora, $f) use ($dados, &$n) { $dados->salvarWhatsApp(['idMensagem' => 'm' . ++$n, 'telefone' => $tel, 'recebidoEm' => "2026-12-27 $hora-03:00", 'codigo' => null, 'frasePronta' => true] + $f); };
    $A = '+5521999990001'; $B = '+5521999990002'; $C = '+5521999990003'; $D = '+5521999990004'; $E = '+5521999990005'; $F = '+5521999990006';
    $toque($g(1), '10:00:00', $unha); $toque($g(1), '10:01:00', $unha); $msg($A, '10:02:00', $unha);  // A: ligado (dois toques do mesmo clique)
    $msg($B, '10:05:00', $unha);                                                                    // B: o clique já é da A
    $toque($g(2), '12:00:00', $abc); $toque($g(3), '12:01:00', $abc); $msg($C, '12:02:00', $abc);     // C: dois cliques possíveis
    $toque($g(4), '14:00:00', $abc); $msg($D, '14:01:00', $unha);                                    // D: frase diferente
    $msg($E, '15:30:00', $abc);                                                                     // E: passou de 60 minutos
    $msg($F, '16:00:00', $unha); $toque($g(6), '18:00:00', $unha); $msg($F, '18:01:00', $unha);       // F: escreveu duas vezes, a segunda ligada

    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE trinks_eventos (tipo_de_evento INT, payload TEXT, recebido_em TEXT)');
    $pdo->exec('CREATE TABLE trinks_vendas (id_cliente_estabelecimento INT, data_fechamento TEXT, total_recebido REAL, estornada INT)');
    foreach ([$A, $B, $C, $D, $E, $F] as $i => $t) {
        $pdo->prepare('INSERT INTO trinks_eventos VALUES (3, ?, ?)')->execute([json_encode(['IdDoClienteNoEstabelecimento' => $i + 1, 'Telefone' => [['DDD' => '21', 'Numero' => substr($t, 5)]]]), '2026-12-27 19:00:00']);
        $pdo->prepare('INSERT INTO trinks_vendas VALUES (?, ?, 100, 0)')->execute([$i + 1, '2026-12-28 10:00:00']);
    }
    $r = (new Conversoes($pdo, $dados))->montar(new DateTimeImmutable('2026-12-29 12:00:00', $tz));
    igual(6, count($r['conversoes']));
    $ids = array_values(array_filter(array_column($r['conversoes'], 'gclid')));
    sort($ids);
    igual([$g(1), $g(6)], $ids);
    igual(2, $r['contagem']['mensagensLigadasAoToque']);
    igual(1, $r['contagem']['mensagensAmbiguas']);
    igual(4, $r['contagem']['viraramVendaPorTelefone']);
});

teste('Conversões: dois cliques iguais, vale o toque feito segundos antes da mensagem', function () {
    $f = WhatsAppMeta::origem('Olá! Quero uma avaliação.');
    $rodar = function (array $toques, string $msg) use ($f) {
        $dados = new Armazenamento(pastaTemp());
        foreach ($toques as $i => $h) $dados->salvarClique(['em' => "2026-12-28 $h-03:00", 'codigo' => '', 'gclid' => "Cj0KCQiA_empate_$i", 'frase' => $f]);
        $dados->salvarWhatsApp(['idMensagem' => 'e1', 'telefone' => '+5521999990001', 'recebidoEm' => "2026-12-28 $msg-03:00", 'codigo' => null, 'frasePronta' => true] + $f);
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE trinks_eventos (tipo_de_evento INT, payload TEXT, recebido_em TEXT)');
        $pdo->exec('CREATE TABLE trinks_vendas (id_cliente_estabelecimento INT, data_fechamento TEXT, total_recebido REAL, estornada INT)');
        $pdo->prepare('INSERT INTO trinks_eventos VALUES (3, ?, ?)')->execute([json_encode(['IdDoClienteNoEstabelecimento' => 1, 'Telefone' => [['DDD' => '21', 'Numero' => '99999-0001']]]), '2026-12-28 14:00:00']);
        $pdo->exec("INSERT INTO trinks_vendas VALUES (1, '2026-12-28 15:00:00', 130, 0)");
        $r = (new Conversoes($pdo, $dados))->montar(new DateTimeImmutable('2026-12-29 12:00:00', new DateTimeZone('America/Sao_Paulo')));
        return [$r['conversoes'][0]['gclid'], $r['contagem']['mensagensAmbiguas']];
    };
    igual(['Cj0KCQiA_empate_1', 0], $rodar(['12:43:51', '13:17:06'], '13:17:11'), 'um antigo e um de 5 s antes');
    igual([null, 1], $rodar(['13:16:55', '13:17:06'], '13:17:11'), 'dois recentes: não chuta');
    igual([null, 1], $rodar(['12:43:51', '13:10:00'], '13:17:11'), 'nenhum recente: não chuta');
    igual([null, 1], $rodar(['12:43:51', '13:17:40'], '13:17:11'), 'toque depois da mensagem não desempata');
});

teste('index.php: health, 404, token e evento', function () {
    $home = pastaTemp(); mkdir("$home/trinks-webhook");
    file_put_contents("$home/trinks-webhook/config.php", "<?php return ['token' => 'tk123', 'aceitarSemAssinatura' => true];");
    $porta = random_int(20000, 40000);
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$porta", __DIR__ . '/../index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, null, ['HOME' => $home]);
    try {
        usleep(400000);
        $req = function (string $metodo, string $caminho, ?string $corpo = null) use ($porta) {
            $ctx = stream_context_create(['http' => ['method' => $metodo, 'ignore_errors' => true, 'content' => $corpo, 'header' => "Content-Type: text/plain\r\nx-amz-sns-message-type: Notification"]]);
            $b = file_get_contents("http://127.0.0.1:$porta$caminho", false, $ctx);
            preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $r);
            return [(int)$r[1], json_decode($b, true)];
        };
        igual(200, $req('GET', '/health')[0]);
        igual(404, $req('GET', '/qualquer')[0]);
        igual(405, $req('GET', '/webhook')[0]);
        $msg = json_encode(['Type' => 'Notification', 'MessageId' => 'h1', 'Message' => json_encode(payload('03-inclusao-de-cliente.json')), 'Timestamp' => 't']);
        igual(401, $req('POST', '/webhook', $msg)[0]);
        [$s, $b] = $req('POST', '/webhook?token=tk123', $msg);
        igual(200, $s); igual('inclusao-de-cliente', $b['evento']);
        verdade(is_dir("$home/trinks-webhook/dados/eventos"), 'dados não gravados fora da pasta pública');
        igual(404, $req('GET', '/whatsapp')[0], 'whatsapp sem configuração');
        igual(401, $req('GET', '/resumo')[0], 'resumo exige token');
        igual(200, $req('GET', '/resumo?token=tk123')[0], 'resumo sem banco');
        igual(401, $req('GET', '/conversoes.csv?chave=x')[0], 'conversões com chave errada');
        igual(400, $req('POST', '/clique', '{"c":"A7K3"}')[0], 'clique sem gclid');
        igual(204, $req('POST', '/clique', '{"c":"A7K3","g":"Cj0KCQiA_teste12345"}')[0], 'clique válido');
        igual(204, $req('POST', '/clique', '{"g":"Cj0KCQiA_teste12345","t":"Olá! Quero uma avaliação."}')[0], 'toque sem código');
        verdade(is_dir("$home/trinks-webhook/dados/cliques"), 'clique não gravado');
    } finally { proc_terminate($proc); }
});

echo "\n$total testes, " . ($total - $falhas) . " ok, $falhas falha(s)\n";
exit($falhas ? 1 : 0);
