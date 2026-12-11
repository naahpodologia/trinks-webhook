<?php
// Telefones que o Trinks manda em formatos diferentes conforme o evento:
// "(21) 99999-1234", ["(21) 99999-1234"], [{"DDD":"21","Numero":"99999-1234"}] ...

final class Telefones
{
    /** Lista de telefones em texto, sem vazios. */
    public static function extrair($v): array
    {
        if ($v === null) return [];
        if (is_string($v) || is_int($v)) return trim((string)$v) === '' ? [] : [trim((string)$v)];
        if (!is_array($v)) return [];
        if ($v === [] || array_keys($v) === range(0, count($v) - 1)) {
            $saida = [];
            foreach ($v as $item) foreach (self::extrair($item) as $t) $saida[] = $t;
            return array_values(array_unique($saida));
        }
        $num = (string)($v['Numero'] ?? $v['numero'] ?? $v['Telefone'] ?? $v['telefone'] ?? '');
        if (trim($num) === '') return [];
        $ddd = preg_replace('/\D/', '', (string)($v['DDD'] ?? $v['Ddd'] ?? $v['ddd'] ?? ''));
        $ddi = preg_replace('/\D/', '', (string)($v['DDI'] ?? $v['Ddi'] ?? $v['ddi'] ?? ''));
        if ($ddd !== '' && strlen(preg_replace('/\D/', '', $num)) < 10) $num = "($ddd) " . trim($num);
        if ($ddi !== '' && $ddi !== '55') $num = "+$ddi " . $num;
        return [trim($num)];
    }

    /** Compara telefones pelos 8 últimos dígitos com o DDD: "+55 21 99999-1234" e "(21) 99999-1234" -> "2199991234". */
    public static function chave(string $t): string
    {
        $d = preg_replace('/\D/', '', $t);
        if (strlen($d) >= 12 && str_starts_with($d, '55')) $d = substr($d, 2);
        if (strlen($d) < 10) return '';
        return substr($d, 0, 2) . substr($d, -8);
    }
}
