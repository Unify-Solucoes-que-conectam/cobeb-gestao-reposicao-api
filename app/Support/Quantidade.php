<?php

namespace App\Support;

/**
 * Números vindos das planilhas de importação, no formato brasileiro:
 * o ponto separa milhar ("2.200" = 2200) e a vírgula separa decimais ("1.234,56").
 *
 * O front-end envia células numéricas do .xlsx já com vírgula decimal, então aqui
 * um ponto seguido de exatamente três dígitos é sempre milhar.
 */
class Quantidade
{
    private const MAX_INTEIRO = 2147483647;

    /** Converte o texto em número ou retorna null quando não é um número válido. Usado também para valores monetários. */
    public static function parseNumero(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        // Remove qualquer espaço, inclusive o não separável (U+00A0) e o fino (U+202F)
        // que planilhas exportadas costumam usar.
        $raw = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $value) ?? '';
        $sinal = '';
        if (str_starts_with($raw, '-')) {
            $sinal = '-';
            $raw = substr($raw, 1);
        }

        if (preg_match('/^(\d+|\d{1,3}(?:\.\d{3})+)(?:,(\d+))?$/', $raw, $m)) {
            // "2200", "2.200", "1.000.000", "150,05", "2.200,50"
            $numero = str_replace('.', '', $m[1]) . (isset($m[2]) ? '.' . $m[2] : '');
        } elseif (preg_match('/^\d+\.\d+$/', $raw)) {
            // "150.05": não é milhar (milhar tem três dígitos depois do ponto)
            $numero = $raw;
        } else {
            return null;
        }

        return (float) ($sinal . $numero);
    }

    /**
     * Retorna a quantidade como inteiro positivo ou lança exceção com a mensagem informada.
     * O sistema não trabalha com quantidades fracionadas: "2.200" é 2200 e "150,05" é recusado.
     */
    public static function parseInteiroPositivo(mixed $value, string $mensagem = 'A quantidade deve ser um número inteiro positivo.'): int
    {
        $numero = self::parseNumero($value);
        if ($numero === null || $numero < 1 || $numero > self::MAX_INTEIRO) {
            throw new \RuntimeException(self::comValor($mensagem, $value));
        }

        if (floor($numero) !== $numero) {
            throw new \RuntimeException(self::comValor('A quantidade não pode ter casas decimais; informe apenas quantidades inteiras.', $value));
        }

        return (int) $numero;
    }

    private static function comValor(string $mensagem, mixed $value): string
    {
        $recebido = trim((string) $value);

        return $recebido === '' ? $mensagem : rtrim($mensagem, '.') . " (valor recebido: \"{$recebido}\").";
    }
}
