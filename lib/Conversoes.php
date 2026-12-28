<?php
// Conversões off-line para o Google Ads: "quem veio do anúncio virou cliente e pagou".
//
// Liga três coisas pelo caminho:
//   1. toque no botão do WhatsApp por quem veio do anúncio -> o site grava aqui, sem aparecer na mensagem,
//      o gclid + a frase pronta que abriu  (<dados>/cliques)
//   2. mensagem no WhatsApp com a frase pronta do anúncio -> o receptor grava telefone e hora (<dados>/whatsapp)
//      (em 11/12/2026 a mensagem levava um código curto, "(A7K3)"; quem mandou com código continua valendo)
//   3. venda no Trinks de um cliente com esse telefone (o 1º pagamento acima de zero depois da mensagem)
// e devolve um CSV no formato de importação do Google Ads.
//   - Mensagem ligada a um toque com gclid: vai o gclid. A ligação é feita quando a mensagem chega até
//     JANELA_TOQUE minutos depois do toque, com a mesma campanha, assunto e idioma, e só existe UM clique possível.
//     Se dois cliques diferentes servirem, vale o único feito até TOQUE_IMEDIATO segundos antes da mensagem;
//     se nenhum ou mais de um for tão recente, não chuta: segue pelo telefone.
//   - Sem gclid: vai o telefone do cliente em SHA-256. O Google só reconhece esse telefone se a pessoa também o tiver
//     digitado em um formulário do site com a tag do Google (o site não tem formulário).
// Nunca sai nome, e-mail nem telefone aberto.
//
// Regras:
// - a mensagem com código precisa chegar até JANELA_MENSAGEM dias depois do clique com aquele código;
// - a venda precisa ser até JANELA_VENDA dias depois da mensagem e até 90 dias depois do clique (limite do Google);
//   sem clique conhecido, conta a hora da mensagem;
// - uma conversão por cliente (a primeira) e uma por clique; estornos não contam; venda de R$ 0 (avaliação) não conta.

require_once __DIR__ . '/Armazenamento.php';
require_once __DIR__ . '/Telefones.php';

final class Conversoes
{
    public const JANELA_MENSAGEM = 7;
    public const JANELA_TOQUE = 60; // minutos entre o toque no botão do site e a chegada da mensagem
    public const TOQUE_IMEDIATO = 30; // segundos: desempata quando dois cliques servem (na prática a mensagem chega em 2 a 7 s)
    public const JANELA_VENDA = 60;
    public const LIMITE_GOOGLE = 90;
    public const NOME_PADRAO = 'Cliente atendida';

    public function __construct(private ?PDO $pdo, private Armazenamento $dados, private string $nome = self::NOME_PADRAO) {}

    /** Valida e grava o clique vindo do site. Devolve true se gravou. */
    public static function registrarClique(Armazenamento $dados, string $corpo): bool
    {
        $j = json_decode($corpo, true);
        if (!is_array($j)) return false;
        $cod = strtoupper((string)($j['c'] ?? ''));
        // Sem código: precisa vir a frase pronta que o botão abriu. Só a origem dela é guardada, não o texto.
        require_once __DIR__ . '/WhatsAppMeta.php';
        $frase = is_string($j['t'] ?? null) ? WhatsAppMeta::origem(mb_substr($j['t'], 0, 300)) : null;
        if ($cod === '' ? $frase === null : !preg_match('/^[' . preg_quote(self::alfabeto(), '/') . ']{4}$/', $cod)) return false;
        $id = fn($k) => preg_match('/^[A-Za-z0-9_\-]{10,250}$/', (string)($j[$k] ?? '')) ? (string)$j[$k] : null;
        $g = $id('g'); $gb = $id('gb'); $wb = $id('wb');
        if ($g === null && $gb === null && $wb === null) return false;
        $txt = fn($k, $n = 40) => mb_substr(preg_replace('/[^\w\/\-\.]/u', '', (string)($j[$k] ?? '')), 0, $n);
        $dados->salvarClique([
            'em' => (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:sP'),
            'codigo' => $cod, 'gclid' => $g, 'gbraid' => $gb, 'wbraid' => $wb,
            'campanha' => $txt('camp'), 'conteudo' => $txt('ct'), 'pagina' => $txt('p', 80),
        ] + ($frase !== null ? ['frase' => $frase] : []));
        return true;
    }

    private static function alfabeto(): string
    {
        require_once __DIR__ . '/WhatsAppMeta.php';
        return WhatsAppMeta::ALFABETO_CODIGO;
    }

    /**
     * Monta as conversões. $agora para testes.
     * @return array{conversoes: list<array>, contagem: array}
     */
    public function montar(?DateTimeImmutable $agora = null): array
    {
        $tz = new DateTimeZone('America/Sao_Paulo');
        $agora ??= new DateTimeImmutable('now', $tz);
        $cont = ['cliques' => 0, 'mensagensComCodigo' => 0, 'mensagensLigadasAoClique' => 0, 'comGclid' => 0,
                 'mensagensSoFrasePronta' => 0, 'mensagensLigadasAoToque' => 0, 'mensagensAmbiguas' => 0, 'contatosPorTelefone' => 0,
                 'viraramVenda' => 0, 'viraramVendaPorGclid' => 0, 'viraramVendaPorTelefone' => 0, 'foraDoPrazoDoGoogle' => 0];

        // 1. Cliques por código
        $cliques = []; $toques = []; $donoDoToque = [];
        foreach ($this->dados->lerLinhas('cliques') as $c) {
            $cont['cliques']++;
            if (($c['codigo'] ?? '') !== '') $cliques[(string)$c['codigo']][] = $c;
            elseif (is_array($c['frase'] ?? null) && ($hc = self::hora((string)($c['em'] ?? ''), $tz))) $toques[] = [$c, $hc];
        }

        // 2. Mensagens de anúncio -> contato com gclid (código ligado ao clique) ou só por telefone (frase pronta)
        $contatos = [];
        foreach ($this->dados->lerLinhas('whatsapp') as $m) {
            $cod = (string)($m['codigo'] ?? '');
            $frase = !empty($m['frasePronta']);
            if ($cod === '' && !$frase) continue;
            $hm = self::hora((string)($m['recebidoEm'] ?? ''), $tz);
            if (!$hm) continue;
            $k = Telefones::chave((string)($m['telefone'] ?? ''));
            if ($k === '') continue;
            $melhor = null;
            if ($cod !== '') {
                $cont['mensagensComCodigo']++;
                foreach ($cliques[$cod] ?? [] as $c) {
                    $hc = self::hora((string)($c['em'] ?? ''), $tz);
                    if (!$hc || $hc > $hm->modify('+5 minutes') || $hc < $hm->modify('-' . self::JANELA_MENSAGEM . ' days')) continue;
                    if ($melhor === null || $hc > $melhor[1]) $melhor = [$c, $hc];
                }
                if ($melhor !== null) $cont['mensagensLigadasAoClique']++;
            } else {
                $cont['mensagensSoFrasePronta']++;
                $possiveis = self::toquesPossiveis($toques, $donoDoToque, $m, $hm, $k);
                if (count($possiveis) === 1) {
                    $melhor = reset($possiveis);
                    $donoDoToque[key($possiveis)] = $k;
                    $cont['mensagensLigadasAoToque']++;
                } elseif ($possiveis) {
                    $cont['mensagensAmbiguas']++;
                }
            }
            if ($melhor !== null && !empty($melhor[0]['gclid'])) {
                $cont['comGclid']++;
                $contatos[] = ['chave' => $k, 'mensagem' => $hm, 'clique' => $melhor[1], 'gclid' => $melhor[0]['gclid'],
                               'campanha' => $melhor[0]['campanha'] ?? ''];
            } else {
                // Sem gclid: segue pelo telefone. Sem clique conhecido, a hora da mensagem faz as vezes do clique.
                $cont['contatosPorTelefone']++;
                $contatos[] = ['chave' => $k, 'mensagem' => $hm, 'clique' => $melhor[1] ?? $hm, 'gclid' => null,
                               'campanha' => $melhor[0]['campanha'] ?? ($m['campanha'] ?? '')];
            }
        }
        if (!$contatos || $this->pdo === null) return ['conversoes' => [], 'contagem' => $cont];
        // Ordem: mensagem mais antiga primeiro; na mesma hora, o contato com gclid antes do contato só por telefone.
        usort($contatos, fn($a, $b) => [$a['mensagem'], $a['gclid'] === null] <=> [$b['mensagem'], $b['gclid'] === null]);
        $desde = $contatos[0]['mensagem']->modify('-2 days')->format('Y-m-d H:i:s');

        // 3. Telefone -> clientes (pelos eventos guardados: cliente e fechamento de conta trazem o telefone)
        $porTelefone = [];
        $telefoneDoCliente = [];
        $st = $this->pdo->prepare("SELECT tipo_de_evento, payload FROM trinks_eventos WHERE tipo_de_evento IN (1, 3, 4) AND recebido_em >= ?");
        $st->execute([$desde]);
        while ($l = $st->fetch(PDO::FETCH_ASSOC)) {
            $p = json_decode((string)$l['payload'], true);
            if (!is_array($p) || !isset($p['IdDoClienteNoEstabelecimento'])) continue;
            $tels = Telefones::extrair((int)$l['tipo_de_evento'] === 1 ? ($p['TelefoneDoCliente'] ?? null) : ($p['Telefone'] ?? null));
            foreach ($tels as $t) {
                $k = Telefones::chave($t);
                if ($k === '') continue;
                $cli = (int)$p['IdDoClienteNoEstabelecimento'];
                $porTelefone[$k][$cli] = true;
                $telefoneDoCliente[$cli][$k] = $t;
            }
        }

        // 4. Vendas pagas (sem estorno, acima de zero) desde o primeiro contato
        $vendas = [];
        $st = $this->pdo->prepare("SELECT id_cliente_estabelecimento, data_fechamento, total_recebido FROM trinks_vendas
            WHERE estornada = 0 AND data_fechamento >= ? AND total_recebido > 0 ORDER BY data_fechamento");
        $st->execute([$desde]);
        while ($v = $st->fetch(PDO::FETCH_ASSOC)) $vendas[(int)$v['id_cliente_estabelecimento']][] = $v;

        // 5. Primeira venda depois da mensagem, uma por cliente e por clique
        $saida = []; $clientesUsados = []; $gclidsUsados = [];
        foreach ($contatos as $c) {
            if ($c['gclid'] !== null && isset($gclidsUsados[$c['gclid']])) continue;
            $achou = null;
            foreach (array_keys($porTelefone[$c['chave']] ?? []) as $cli) {
                if (isset($clientesUsados[$cli])) continue;
                foreach ($vendas[$cli] ?? [] as $v) {
                    $hv = self::hora((string)$v['data_fechamento'], $tz);
                    if (!$hv || $hv < $c['mensagem'] || $hv > $c['mensagem']->modify('+' . self::JANELA_VENDA . ' days')) continue;
                    if ($achou === null || $hv < $achou[1]) $achou = [$cli, $hv, (float)$v['total_recebido']];
                    break;
                }
            }
            if ($achou === null) continue;
            // Quem escreveu mais de uma vez antes de pagar: vale o contato ligado ao clique, se houver.
            if ($c['gclid'] === null) {
                foreach ($contatos as $o) {
                    if ($o['gclid'] !== null && $o['chave'] === $c['chave'] && $o['mensagem'] <= $achou[1] && !isset($gclidsUsados[$o['gclid']])) { $c = $o; break; }
                }
            }
            $cont['viraramVenda']++;
            if ($achou[1] > $c['clique']->modify('+' . self::LIMITE_GOOGLE . ' days') || $c['clique'] < $agora->modify('-' . self::LIMITE_GOOGLE . ' days')) {
                $cont['foraDoPrazoDoGoogle']++;
                continue;
            }
            $clientesUsados[$achou[0]] = true;
            $linha = ['gclid' => $c['gclid'], 'telefoneHash' => null, 'nome' => $this->nome,
                      'hora' => $achou[1]->format('Y-m-d H:i:sP'), 'valor' => round($achou[2], 2), 'campanha' => $c['campanha']];
            if ($c['gclid'] !== null) {
                $gclidsUsados[$c['gclid']] = true;
                $cont['viraramVendaPorGclid']++;
            } else {
                $e164 = self::e164($telefoneDoCliente[$achou[0]][$c['chave']] ?? '');
                if ($e164 === '') continue;
                $linha['telefoneHash'] = hash('sha256', $e164);
                $cont['viraramVendaPorTelefone']++;
            }
            $saida[] = $linha;
        }
        return ['conversoes' => $saida, 'contagem' => $cont];
    }

    /**
     * Toques no botão do site que podem ter gerado esta mensagem: mesma campanha, assunto e idioma, até JANELA_TOQUE
     * minutos antes, ainda sem outro telefone como dono. Um por clique do Google (vale o toque mais recente).
     * Se sobrar mais de um clique e o serviço da mensagem apontar um só, fica esse; senão, o único feito segundos antes.
     * @return array<string, array{0:array,1:DateTimeImmutable}>
     */
    private static function toquesPossiveis(array $toques, array $dono, array $m, DateTimeImmutable $hm, string $telefone): array
    {
        $saida = [];
        foreach ($toques as [$c, $hc]) {
            if ($hc > $hm->modify('+2 minutes') || $hc < $hm->modify('-' . self::JANELA_TOQUE . ' minutes')) continue;
            foreach (['campanha', 'assunto', 'idioma'] as $campo) {
                if (($c['frase'][$campo] ?? null) !== ($m[$campo] ?? null)) continue 2;
            }
            $id = (string)($c['gclid'] ?? $c['gbraid'] ?? $c['wbraid'] ?? '');
            if ($id === '' || (isset($dono[$id]) && $dono[$id] !== $telefone)) continue;
            if (!isset($saida[$id]) || $hc > $saida[$id][1]) $saida[$id] = [$c, $hc];
        }
        if (count($saida) > 1) {
            $mesmo = array_filter($saida, fn($x) => ($x[0]['frase']['servico'] ?? null) === ($m['servico'] ?? null));
            if (count($mesmo) === 1) return $mesmo;
            $imediato = array_filter($saida, fn($x) => $x[1] <= $hm && $x[1] >= $hm->modify('-' . self::TOQUE_IMEDIATO . ' seconds'));
            if (count($imediato) === 1) return $imediato;
        }
        return $saida;
    }

    /**
     * Telefone brasileiro do cadastro do Trinks no formato E.164 que o Google pede antes do SHA-256 (+5521999991234).
     * Celular salvo sem o 9 (DDD + 8 dígitos começando com 6 a 9) ganha o 9. Vazio se não der para normalizar.
     */
    public static function e164(string $t): string
    {
        $d = preg_replace('/\D/', '', $t);
        if (strlen($d) >= 12 && str_starts_with($d, '55')) $d = substr($d, 2);
        if (strlen($d) === 10 && strpos('6789', $d[2]) !== false) $d = substr($d, 0, 2) . '9' . substr($d, 2);
        if (strlen($d) !== 10 && strlen($d) !== 11) return '';
        return '+55' . $d;
    }

    /** CSV no modelo de importação de conversões off-line do Google Ads (hora com fuso, ex. -03:00; sem a linha Parameters, que a Central de dados não lê), com gclid ou telefone. */
    public static function csv(array $conversoes): string
    {
        $l = ['Google Click ID,Phone Number,Conversion Name,Conversion Time,Conversion Value,Conversion Currency'];
        foreach ($conversoes as $c) {
            $l[] = implode(',', [$c['gclid'] ?? '', $c['gclid'] ? '' : ($c['telefoneHash'] ?? ''), '"' . str_replace('"', '', $c['nome']) . '"',
                $c['hora'], number_format($c['valor'], 2, '.', ''), 'BRL']);
        }
        return implode("\r\n", $l) . "\r\n";
    }

    private static function hora(string $s, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (trim($s) === '') return null;
        try { return (new DateTimeImmutable($s, $tz))->setTimezone($tz); } catch (Throwable $e) { return null; }
    }
}
