<?php
// Webhook do WhatsApp (Meta Cloud API) para ligar o telefone de quem chamou no WhatsApp
// ao clique no anúncio do Google.
//
// Este receptor só LÊ: não envia mensagens e não mexe na conta. Ele recebe o mesmo aviso de
// "mensagem recebida" que a Meta manda para os outros apps inscritos na conta (ex.: Retorne).
//
// Privacidade: o texto da mensagem é descartado. Só é guardado o que liga a conversa ao anúncio:
// telefone, hora, código curto do anúncio (ex.: "(A7K3)") e, quando a frase pronta do site foi usada,
// a campanha, o assunto e o serviço que a frase indica (ex.: campanha "abc", assunto "unha").
// Mensagens sem código e sem frase pronta não entram em <dados>/whatsapp/.
// As frases vêm do site (naahpodologia/site-naah, _build/lib.py): mudou lá, mude aqui.
//
// Gravação: <dados>/whatsapp/AAAA-MM-DD.jsonl (um contato de anúncio por linha; lido pelas conversões do Ads).
// Desde 18/12/2026 também: <dados>/contatos/AAAA-MM-DD.jsonl, com a origem de todo contato (anúncio, site,
// Google Meu Negócio, Instagram etc.) e uma linha para o primeiro contato de cada telefone, sem o texto.
// Essa pasta fica à parte para não entrar nas conversões do Google Ads.

require_once __DIR__ . '/Armazenamento.php';

final class WhatsAppMeta
{
    // Alfabeto sem caracteres ambíguos (sem I, L, O, 0, 1).
    public const ALFABETO_CODIGO = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    // Começos das frases prontas dos botões do site (sem acento e em minúsculas para comparar).
    public const FRASES_PRONTAS = ['ola! quero uma avaliacao', 'ola! quero marcar uma avaliacao', 'ola! quero fazer uma avaliacao'];

    // Começo da frase => [campanha, idioma]. Os mais longos primeiro. Campanha = utm_campaign do sufixo de URL no Google Ads.
    public const CAMPANHAS = [
        'ola! quero marcar uma avaliacao' => ['local', 'pt'],        // Clique - Termos de Localização - Cidade RJ
        'ola! quero fazer uma avaliacao' => ['sem_campanha', 'pt'],  // anúncio sem sufixo de URL
        'ola! quero uma avaliacao' => ['abc', 'pt'],                 // ABC - Segunda a sábado
        "hello! i'd like to book an assessment" => ['estrangeiros', 'en'],
        'hola! quiero reservar una evaluacion' => ['estrangeiros', 'es'],
    ];

    // Começo da frase => origem, para quem NÃO veio de anúncio. Os mais longos primeiro.
    // Site sem anúncio: frases de _build/lib.py. Os demais: links por ponto de contato (Google Meu Negócio, Instagram...).
    public const ORIGENS = [
        'ola! vi a naah no google maps' => 'gmn_perfil',
        'ola! vi o post da naah no google' => 'gmn_post',
        'ola! vim pelo site da naah pelo google maps' => 'gmn_site',
        'ola! vim pelo instagram da naah' => 'instagram_bio',
        'ola! vi o story da naah' => 'instagram_story',
        'ola! vi o reels da naah' => 'instagram_reels',
        'ola! vim pelo tiktok da naah' => 'tiktok',
        'ola! vi o status da naah' => 'whatsapp_status',
        'ola! recebi a mensagem da naah' => 'retorne',
        'ola! peguei o cartao da naah' => 'cartao_loja',
        'ola! li um texto no blog da naah' => 'site_blog',
        'ola! vim pelo site da naah' => 'site',
        'ola! gostaria de agendar' => 'site',
        'ola! estou com' => 'site',
        'ola! quero um cartao presente da naah' => 'site',
        'hello! i found naah on the website' => 'site',
        "hello! i'd like to book" => 'site',
        'hello! i have an ingrown' => 'site',
        'hello! i think i have' => 'site',
        'hola! vi el sitio de naah' => 'site',
        'hola! me gustaria reservar' => 'site',
        'hola! tengo una' => 'site',
        'hola! creo que tengo' => 'site',
        "bonjour ! j'ai vu le site de naah" => 'site',
        "bonjour ! j'aimerais" => 'site',
        'hallo! ich habe die website von naah' => 'site',
        'hallo! ich möchte' => 'site',
        // Faixa de recesso (todas as páginas; Natal e Ano Novo) e botões próprios de algumas páginas.
        'ola! vi o aviso de recesso no site' => 'site',
        'hello! i saw the holiday notice on the website' => 'site',
        'hola! vi el aviso de cierre en el sitio' => 'site',
        "bonjour ! j'ai vu l'avis de fermeture sur le site" => 'site',
        'hallo! ich habe den hinweis auf der website gesehen' => 'site',
        'ola! vim pelo blog da naah' => 'site_blog',
        'ola! vi os valores no site' => 'site',
        'ola! moro no catete e gostaria de agendar' => 'site',
        'ola! moro no cosme velho e gostaria de agendar' => 'site',
        'ola! moro no flamengo e gostaria de agendar' => 'site',
        'ola! moro em laranjeiras e gostaria de agendar' => 'site',
        'ola! tenho diabetes e gostaria de agendar' => 'site',
        'ola! sou corredor(a) e gostaria de agendar' => 'site',
        'ola! suspeito de bicho-de-pe' => 'site',
        'ola! gostaria de saber se da para reconstruir' => 'site',
        "hello! i'd like a naah gift card" => 'site',
        'hola! me gustaria una tarjeta regalo de naah' => 'site',
        'hallo! ich hätte gern einen gutschein von naah' => 'site',
        'hallo! ich habe einen eingewachsenen' => 'site',
        'hallo! ich glaube, ich habe einen sandfloh' => 'site',
        "bonjour ! j'ai un ongle incarne" => 'site',
        'bonjour ! je pense avoir une puce chique' => 'site',
    ];

    // O que vem depois do começo da frase => assunto (página de entrada do anúncio).
    public const ASSUNTOS = [
        'da minha unha' => 'unha', 'de micose' => 'micose', 'para meu filho' => 'infantil', 'dos meus pes' => 'calos_pes',
        'de podologia' => 'podologia', 'e um spa dos pes' => 'spa_pes', 'em casa' => 'domiciliar',
        'em laranjeiras' => 'laranjeiras', 'no catete' => 'catete', 'no flamengo' => 'flamengo', 'aqui perto' => 'perto',
    ];

    public function __construct(private array $cfg, private Armazenamento $dados) {}

    public function configurado(): bool
    {
        return ($this->cfg['verifyToken'] ?? '') !== '' && ($this->cfg['appSecret'] ?? '') !== '';
    }

    /**
     * Verificação do webhook (GET com hub.mode, hub.verify_token, hub.challenge).
     * @return array{0:int,1:string} status e corpo em texto
     */
    public function verificar(array $query): array
    {
        $esperado = (string)($this->cfg['verifyToken'] ?? '');
        $modo = (string)($query['hub_mode'] ?? $query['hub.mode'] ?? '');
        $token = (string)($query['hub_verify_token'] ?? $query['hub.verify_token'] ?? '');
        $desafio = (string)($query['hub_challenge'] ?? $query['hub.challenge'] ?? '');
        if ($esperado === '' || $modo !== 'subscribe' || !hash_equals($esperado, $token)) return [403, 'proibido'];
        return [200, $desafio];
    }

    public function assinaturaValida(string $corpo, ?string $cabecalho): bool
    {
        $segredo = (string)($this->cfg['appSecret'] ?? '');
        if ($segredo === '' || !$cabecalho || !str_starts_with($cabecalho, 'sha256=')) return false;
        return hash_equals('sha256=' . hash_hmac('sha256', $corpo, $segredo), $cabecalho);
    }

    /**
     * Aviso da Meta (POST). Responde 200 sempre que a assinatura confere, para a Meta não reenviar à toa.
     * @return array{0:int,1:array}
     */
    public function processar(string $corpo, ?string $assinatura): array
    {
        if (!$this->assinaturaValida($corpo, $assinatura)) {
            $this->dados->log('aviso', 'whatsapp: assinatura inválida');
            return [403, ['erro' => 'assinatura inválida']];
        }
        $json = json_decode($corpo, true);
        if (!is_array($json)) return [200, ['ok' => true, 'guardados' => 0]];

        $guardados = 0;
        foreach (self::contatos($json) as $c) {
            $this->dados->salvarWhatsApp($c);
            $guardados++;
        }
        // Origem de todos os contatos, em pasta à parte. Uma falha aqui nunca derruba o aviso.
        $contatos = 0;
        try {
            $contatos = $this->salvarContatos($json);
        } catch (Throwable $e) {
            $this->dados->log('erro', 'whatsapp: contatos não gravados', ['erro' => $e->getMessage()]);
        }
        // Registro mínimo para diagnóstico: só contagens, nunca telefone nem texto.
        $this->dados->log('info', 'whatsapp: aviso recebido', ['mensagens' => self::contarMensagens($json), 'guardados' => $guardados, 'contatos' => $contatos]);
        return [200, ['ok' => true, 'guardados' => $guardados]];
    }

    public static function contarMensagens(array $json): int
    {
        $n = 0;
        foreach ($json['entry'] ?? [] as $e) foreach ($e['changes'] ?? [] as $m) $n += count((array)($m['value']['messages'] ?? []));
        return $n;
    }

    /** Extrai das mensagens recebidas só os contatos que vieram de anúncio (código ou frase pronta). */
    public static function contatos(array $json): array
    {
        $saida = [];
        foreach ($json['entry'] ?? [] as $entrada) {
            foreach ($entrada['changes'] ?? [] as $mudanca) {
                if (($mudanca['field'] ?? '') !== 'messages') continue;
                $valor = $mudanca['value'] ?? [];
                foreach ($valor['messages'] ?? [] as $m) {
                    $texto = (string)($m['text']['body'] ?? $m['button']['text'] ?? '');
                    $codigo = self::codigo($texto);
                    $origem = self::origem($texto);
                    $frase = $origem !== null;
                    if ($codigo === null && !$frase) continue;
                    $saida[] = [
                        'idMensagem' => (string)($m['id'] ?? ''),
                        'telefone' => self::telefone((string)($m['from'] ?? '')),
                        'recebidoEm' => self::horaBrasilia((int)($m['timestamp'] ?? 0)),
                        'codigo' => $codigo,
                        'frasePronta' => $frase,
                        'campanha' => $origem['campanha'] ?? null,
                        'assunto' => $origem['assunto'] ?? null,
                        'servico' => $origem['servico'] ?? null,
                        'idioma' => $origem['idioma'] ?? null,
                        'numeroDaClinica' => (string)($valor['metadata']['display_phone_number'] ?? ''),
                    ];
                }
            }
        }
        return $saida;
    }

    /**
     * Origem pela frase: 'anuncio' (código ou frase de anúncio), uma das ORIGENS, ou null (sem frase conhecida).
     */
    public static function origemContato(string $texto): ?string
    {
        if (self::codigo($texto) !== null || self::origem($texto) !== null) return 'anuncio';
        $t = self::normalizar($texto);
        foreach (self::ORIGENS as $comeco => $origem) if (str_starts_with($t, $comeco)) return $origem;
        return null;
    }

    /** Todas as mensagens recebidas, sem o texto: id, telefone, hora e origem (null = sem frase conhecida). */
    public static function contatosGerais(array $json): array
    {
        $saida = [];
        foreach ($json['entry'] ?? [] as $entrada) {
            foreach ($entrada['changes'] ?? [] as $mudanca) {
                if (($mudanca['field'] ?? '') !== 'messages') continue;
                foreach (($mudanca['value'] ?? [])['messages'] ?? [] as $m) {
                    $texto = (string)($m['text']['body'] ?? $m['button']['text'] ?? '');
                    $saida[] = [
                        'idMensagem' => (string)($m['id'] ?? ''),
                        'telefone' => self::telefone((string)($m['from'] ?? '')),
                        'recebidoEm' => self::horaBrasilia((int)($m['timestamp'] ?? 0)),
                        'origem' => self::origemContato($texto),
                    ];
                }
            }
        }
        return $saida;
    }

    /**
     * Grava em <dados>/contatos/ uma linha por mensagem com frase conhecida e uma para o primeiro contato
     * de cada telefone (a partir de 18/12/2026; quem já era cliente também aparece uma vez). Devolve quantas gravou.
     */
    private function salvarContatos(array $json): int
    {
        $pasta = $this->dados->pasta();
        $arqTel = $pasta . '/contatos-telefones.txt';
        $arqMsg = $pasta . '/contatos-mensagens.txt';
        $tels = is_file($arqTel) ? array_flip(file($arqTel, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $msgs = is_file($arqMsg) ? array_flip(file($arqMsg, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $n = 0;
        foreach (self::contatosGerais($json) as $c) {
            $id = $c['idMensagem'];
            if ($id !== '' && isset($msgs[$id])) continue; // a Meta pode reenviar o mesmo aviso
            $novo = $c['telefone'] !== '' && !isset($tels[$c['telefone']]);
            if (!$novo && $c['origem'] === null) continue;
            $c['primeiroContato'] = $novo;
            $dir = $pasta . '/contatos';
            if (!is_dir($dir)) mkdir($dir, 0750, true);
            $linha = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            if (file_put_contents($dir . '/' . substr($c['recebidoEm'], 0, 10) . '.jsonl', $linha, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('falha ao gravar contatos');
            }
            if ($id !== '') { file_put_contents($arqMsg, $id . "\n", FILE_APPEND | LOCK_EX); $msgs[$id] = true; }
            if ($novo) { file_put_contents($arqTel, $c['telefone'] . "\n", FILE_APPEND | LOCK_EX); $tels[$c['telefone']] = true; }
            $n++;
        }
        return $n;
    }

    /** Código curto entre parênteses, ex.: "Olá! Quero uma avaliação (A7K3)". */
    public static function codigo(string $texto): ?string
    {
        $a = preg_quote(self::ALFABETO_CODIGO, '/');
        return preg_match('/\(\s*([' . $a . ']{4})\s*\)/u', mb_strtoupper($texto), $r) ? $r[1] : null;
    }

    public static function frasePronta(string $texto): bool
    {
        return self::origem($texto) !== null;
    }

    /**
     * Campanha, assunto e serviço indicados pela frase pronta, ou null se a mensagem não começa com uma.
     * Assunto "geral" = frase sem complemento; "outro" = complemento que não está na lista (a pessoa editou a frase).
     * @return array{campanha:string,idioma:string,assunto:string,servico:?string}|null
     */
    public static function origem(string $texto): ?array
    {
        $t = self::normalizar($texto);
        foreach (self::CAMPANHAS as $comeco => [$campanha, $idioma]) {
            if (!str_starts_with($t, $comeco)) continue;
            $resto = ltrim(substr($t, strlen($comeco)));
            $assunto = ($resto === '' || $resto[0] === '.') ? 'geral' : 'outro';
            foreach (self::ASSUNTOS as $c => $a) if (str_starts_with($resto, $c)) { $assunto = $a; break; }
            $servico = preg_match('/(?:Serviço|Service|Servicio):\s*([^.\n]{1,60})/u', $texto, $r) ? trim($r[1]) : null;
            return ['campanha' => $campanha, 'idioma' => $idioma, 'assunto' => $assunto, 'servico' => $servico];
        }
        return null;
    }

    /** Minúsculas, sem acento, sem "¡", apóstrofo reto e espaços simples, para comparar. */
    public static function normalizar(string $texto): string
    {
        $t = mb_strtolower(trim($texto));
        $t = strtr($t, ['á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'õ' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ç' => 'c', 'ñ' => 'n', '¡' => '', '’' => "'", '‘' => "'"]);
        return preg_replace('/\s+/', ' ', $t);
    }

    /** Telefone no formato E.164 (+55...), como o Google Ads pede. */
    public static function telefone(string $waId): string
    {
        $d = preg_replace('/\D/', '', $waId);
        return $d === '' ? '' : '+' . $d;
    }

    public static function horaBrasilia(int $unix): string
    {
        $t = $unix > 0 ? $unix : time();
        return (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:sP');
    }
}
