<?php
// Resumo do Trinks só com números, para o painel semanal da Naah.
//
// As análises automáticas (tarefas agendadas do Claude) não conseguem abrir o banco MySQL, mas leem
// arquivos do site pela API da Hostinger. Este resumo junta o banco e os contatos de anúncio do
// WhatsApp num arquivo JSON dentro da pasta do site (painel/resumo-trinks.json), bloqueado para a web
// pelo .htaccess.
//
// O arquivo não tem nome, telefone, e-mail nem CPF: só contagens e valores por dia, semana e serviço.
//
// Definições:
// - cliente novo cadastrado: data_cadastro do cliente no Trinks naquele dia;
// - cliente novo atendido: primeira venda do cliente no banco, feita até 30 dias depois do cadastro
//   (conta no dia dessa venda; o valor é o que ele pagou nela);
// - contato de anúncio: telefone que chamou no WhatsApp com frase pronta ou código do anúncio
//   (um por telefone por dia); "virou cliente" = telefone igual ao de um cliente cadastrado
//   de 1 dia antes até 30 dias depois do contato.
// - semana: de quinta a quarta, igual à análise semanal do Google Ads (script roda na quinta).

require_once __DIR__ . '/Eventos.php';

final class Resumo
{
    public const DIAS_NOVO = 30;

    public function __construct(private PDO $pdo, private ?string $pastaDados = null) {}

    /** Monta o resumo. $hoje no formato AAAA-MM-DD (horário de Brasília); null = hoje. */
    public function montar(?string $hoje = null, int $diasAtras = 120, int $diasAgenda = 14): array
    {
        $tz = new DateTimeZone('America/Sao_Paulo');
        $hojeD = new DateTimeImmutable($hoje ?? 'now', $tz);
        $hoje = $hojeD->format('Y-m-d');
        $inicio = $hojeD->modify("-$diasAtras days")->format('Y-m-d');
        $fimAgenda = $hojeD->modify("+$diasAgenda days")->format('Y-m-d');

        $dias = [];
        $dia = function (string $d) use (&$dias): void {
            $dias[$d] ??= [
                'data' => $d, 'vendas' => 0, 'recebido' => 0.0, 'servicos' => 0.0, 'produtos' => 0.0, 'descontos' => 0.0,
                'clientesAtendidos' => 0, 'clientesNovosCadastrados' => 0, 'clientesNovosAtendidos' => 0,
                'recebidoClientesNovos' => 0.0, 'contatosAnuncioWhatsApp' => 0, 'contatosAnuncioViraramCliente' => 0,
            ];
        };

        // ---- Vendas (sem estornos)
        $vendas = $this->linhas(
            "SELECT id_transacao, data_fechamento, id_cliente_estabelecimento, total_recebido, total_servicos, total_produtos, total_descontos
             FROM trinks_vendas WHERE estornada = 0 AND data_fechamento IS NOT NULL ORDER BY data_fechamento");
        $primeiraVenda = [];
        $atendidosDia = [];
        foreach ($vendas as $v) {
            $cli = $v['id_cliente_estabelecimento'];
            if ($cli !== null && !isset($primeiraVenda[$cli])) $primeiraVenda[$cli] = $v;
            $d = substr((string)$v['data_fechamento'], 0, 10);
            if ($d < $inicio || $d > $hoje) continue;
            $dia($d);
            $dias[$d]['vendas']++;
            $dias[$d]['recebido'] += (float)$v['total_recebido'];
            $dias[$d]['servicos'] += (float)$v['total_servicos'];
            $dias[$d]['produtos'] += (float)$v['total_produtos'];
            $dias[$d]['descontos'] += (float)$v['total_descontos'];
            if ($cli !== null) $atendidosDia[$d][$cli] = true;
        }
        foreach ($atendidosDia as $d => $c) $dias[$d]['clientesAtendidos'] = count($c);

        // ---- Clientes: cadastros e primeira visita
        $clientes = $this->linhas(
            "SELECT id_cliente_estabelecimento, data_cadastro, origem, como_nos_conheceu, telefones, telefone
             FROM trinks_clientes WHERE data_cadastro IS NOT NULL");
        $cadastro = [];
        $origens = [];
        $porTelefone = [];
        foreach ($clientes as $c) {
            $id = $c['id_cliente_estabelecimento'];
            $dc = substr((string)$c['data_cadastro'], 0, 10);
            $cadastro[$id] = $dc;
            foreach (explode(',', (string)($c['telefones'] ?? $c['telefone'] ?? '')) as $t) {
                $k = self::chaveTelefone($t);
                if ($k !== '') $porTelefone[$k][] = $id;
            }
            if ($dc < $inicio || $dc > $hoje) continue;
            $dia($dc);
            $dias[$dc]['clientesNovosCadastrados']++;
            $sem = self::semana($dc);
            $o = trim((string)($c['como_nos_conheceu'] ?? '')) ?: '(não marcado)';
            $origens[$sem]['comoNosConheceu'][$o] = ($origens[$sem]['comoNosConheceu'][$o] ?? 0) + 1;
            $o2 = trim((string)($c['origem'] ?? '')) ?: '(sem origem)';
            $origens[$sem]['ondeCadastrou'][$o2] = ($origens[$sem]['ondeCadastrou'][$o2] ?? 0) + 1;
        }
        $recebidoNovo = [];
        foreach ($primeiraVenda as $cli => $v) {
            if (!isset($cadastro[$cli])) continue;
            $d = substr((string)$v['data_fechamento'], 0, 10);
            if ($d < $inicio || $d > $hoje) continue;
            $dif = self::diasEntre($cadastro[$cli], $d);
            if ($dif < 0 || $dif > self::DIAS_NOVO) continue;
            $dia($d);
            $dias[$d]['clientesNovosAtendidos']++;
            $dias[$d]['recebidoClientesNovos'] += (float)$v['total_recebido'];
            $recebidoNovo[$cli] = true;
        }

        // ---- Contatos de anúncio no WhatsApp (arquivos do receptor)
        foreach ($this->contatosWhatsApp($inicio, $hoje) as $d => $telefones) {
            $dia($d);
            $dias[$d]['contatosAnuncioWhatsApp'] = count($telefones);
            foreach (array_keys($telefones) as $k) {
                foreach ($porTelefone[$k] ?? [] as $id) {
                    $dif = self::diasEntre($d, $cadastro[$id]);
                    if ($dif >= -1 && $dif <= self::DIAS_NOVO) { $dias[$d]['contatosAnuncioViraramCliente']++; break; }
                }
            }
        }

        ksort($dias);
        foreach ($dias as &$x) foreach (['recebido', 'servicos', 'produtos', 'descontos', 'recebidoClientesNovos'] as $k) $x[$k] = round($x[$k], 2);
        unset($x);

        // ---- Semanas (quinta a quarta)
        $semanas = [];
        foreach ($dias as $d => $x) {
            $s = self::semana($d);
            $semanas[$s] ??= ['inicio' => $s, 'fim' => (new DateTimeImmutable($s))->modify('+6 days')->format('Y-m-d'), 'diasComVenda' => 0, 'clientesAtendidos' => 0];
            foreach ($x as $k => $val) {
                if ($k === 'data' || $k === 'clientesAtendidos') continue;
                $semanas[$s][$k] = is_int($val) ? ($semanas[$s][$k] ?? 0) + $val : round(($semanas[$s][$k] ?? 0) + $val, 2);
            }
            if ($x['vendas'] > 0) $semanas[$s]['diasComVenda']++;
        }
        foreach ($atendidosDia as $d => $c) {
            $s = self::semana($d);
            if (!isset($semanas[$s])) continue;
            $semanas[$s]['_clientes'] = ($semanas[$s]['_clientes'] ?? []) + $c;
        }
        foreach ($semanas as &$s) {
            $s['clientesAtendidos'] = count($s['_clientes'] ?? []);
            unset($s['_clientes']);
            $s['ticketMedio'] = !empty($s['vendas']) ? round($s['recebido'] / $s['vendas'], 2) : null;
            $s['origemClientesNovos'] = $origens[$s['inicio']] ?? null;
        }
        unset($s);
        ksort($semanas);

        // ---- Serviços e produtos por semana (top 15)
        $itens = [];
        foreach ($this->linhas(
            "SELECT v.data_fechamento, i.tipo, i.nome, i.quantidade, i.total
             FROM trinks_venda_itens i JOIN trinks_vendas v ON v.id_transacao = i.id_transacao
             WHERE v.estornada = 0 AND v.data_fechamento >= ?", [$inicio . ' 00:00:00']) as $i) {
            $s = self::semana(substr((string)$i['data_fechamento'], 0, 10));
            $k = ($i['tipo'] ?? '') . '|' . ($i['nome'] ?? '(sem nome)');
            $itens[$s][$k] ??= ['tipo' => $i['tipo'], 'nome' => $i['nome'], 'quantidade' => 0.0, 'total' => 0.0];
            $itens[$s][$k]['quantidade'] += (float)$i['quantidade'];
            $itens[$s][$k]['total'] += (float)$i['total'];
        }
        foreach ($itens as $s => $lista) {
            usort($lista, fn($a, $b) => $b['total'] <=> $a['total']);
            $lista = array_slice($lista, 0, 15);
            foreach ($lista as &$l) { $l['quantidade'] = round($l['quantidade'], 2); $l['total'] = round($l['total'], 2); }
            unset($l);
            if (isset($semanas[$s])) $semanas[$s]['itensMaisVendidos'] = $lista;
        }

        return [
            'geradoEm' => (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:sP'),
            'periodo' => ['inicio' => $inicio, 'fim' => $hoje],
            'observacoes' => [
                'O banco só tem dados desde 27/11/2026 (início do webhook). Antes disso, usar as exportações do Trinks.',
                'Semana = quinta a quarta, igual à análise do Google Ads.',
                'Cliente novo atendido = 1ª venda do cliente no banco até ' . self::DIAS_NOVO . ' dias depois do cadastro no Trinks.',
                'Contato de anúncio = telefone que chamou no WhatsApp com a frase pronta ou o código do anúncio (um por telefone por dia).',
                'Agenda = agendamentos criados ou alterados desde 27/11/2026; é um piso, não a agenda inteira.',
                'Sem nomes, telefones, e-mails ou CPF neste arquivo.',
            ],
            'semanas' => array_values($semanas),
            'dias' => array_values($dias),
            'agenda' => $this->agenda($hoje, $fimAgenda),
        ];
    }

    /** Grava o resumo em $arquivo (escrita atômica). */
    public function gravar(string $arquivo, ?string $hoje = null): array
    {
        $r = $this->montar($hoje);
        $pasta = dirname($arquivo);
        if (!is_dir($pasta)) mkdir($pasta, 0755, true);
        $tmp = $arquivo . '.tmp';
        file_put_contents($tmp, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        rename($tmp, $arquivo);
        return $r;
    }

    /** Agendamentos futuros por dia, lidos do último evento de cada agendamento. */
    private function agenda(string $hoje, string $fim): array
    {
        $porDia = [];
        $status = [];
        foreach ($this->linhas("SELECT inicio, status, id_cliente_estabelecimento, ultimo_payload FROM trinks_agendamentos WHERE excluido = 0") as $a) {
            $p = json_decode((string)($a['ultimo_payload'] ?? ''), true) ?: [];
            $ini = $a['inicio'] ?: ($p['DataHoraInicioDoAgendamento'] ?? $p['DataHoraInicio'] ?? null);
            $d = self::soData($ini);
            if ($d === null || $d < $hoje || $d > $fim) continue;
            $st = trim((string)($a['status'] ?? $p['StatusDoAgendamento'] ?? $p['Status'] ?? '')) ?: '(sem status)';
            $status[$st] = ($status[$st] ?? 0) + 1;
            if (preg_match('/cancel|falt|desmarc/i', $st)) continue;
            $porDia[$d] ??= ['data' => $d, 'agendamentos' => 0, 'clientes' => [], 'valorTabela' => 0.0];
            $porDia[$d]['agendamentos']++;
            if ($a['id_cliente_estabelecimento'] !== null) $porDia[$d]['clientes'][$a['id_cliente_estabelecimento']] = true;
            $porDia[$d]['valorTabela'] += (float)(Eventos::numero($p['PrecoDoServicoNoAgendamento'] ?? null) ?? 0);
        }
        ksort($porDia);
        foreach ($porDia as &$x) { $x['clientes'] = count($x['clientes']); $x['valorTabela'] = round($x['valorTabela'], 2); }
        unset($x);
        return ['ate' => $fim, 'porDia' => array_values($porDia), 'porStatus' => $status];
    }

    /** [dia => [chaveTelefone => true]] dos contatos de anúncio gravados pelo webhook do WhatsApp. */
    private function contatosWhatsApp(string $inicio, string $fim): array
    {
        $saida = [];
        if ($this->pastaDados === null || !is_dir($this->pastaDados . '/whatsapp')) return $saida;
        foreach (glob($this->pastaDados . '/whatsapp/*.jsonl') ?: [] as $arq) {
            foreach (file($arq, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linha) {
                $c = json_decode($linha, true);
                if (!is_array($c)) continue;
                $d = substr((string)($c['recebidoEm'] ?? ''), 0, 10);
                $k = self::chaveTelefone((string)($c['telefone'] ?? ''));
                if ($k === '' || $d < $inicio || $d > $fim) continue;
                $saida[$d][$k] = true;
            }
        }
        ksort($saida);
        return $saida;
    }

    private function linhas(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Compara telefones pelos 8 últimos dígitos com o DDD: "+55 21 99999-1234" e "(21) 99999-1234" -> "2199991234". */
    public static function chaveTelefone(string $t): string
    {
        $d = preg_replace('/\D/', '', $t);
        if (strlen($d) >= 12 && str_starts_with($d, '55')) $d = substr($d, 2);
        if (strlen($d) < 10) return '';
        return substr($d, 0, 2) . substr($d, -8);
    }

    /** Quinta-feira que abre a semana (quinta a quarta) do dia. */
    public static function semana(string $dia): string
    {
        $d = new DateTimeImmutable($dia);
        $volta = ((int)$d->format('N') - 4 + 7) % 7;
        return $d->modify("-$volta days")->format('Y-m-d');
    }

    private static function diasEntre(string $de, string $ate): int
    {
        return (int)(new DateTimeImmutable($de))->diff(new DateTimeImmutable($ate))->format('%r%a');
    }

    private static function soData($v): ?string
    {
        if (!is_string($v) || trim($v) === '') return null;
        $s = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})#', $s, $r)) return "$r[3]-$r[2]-$r[1]";
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $r)) return $r[1] === '0001-01-01' ? null : $r[1];
        return null;
    }
}
