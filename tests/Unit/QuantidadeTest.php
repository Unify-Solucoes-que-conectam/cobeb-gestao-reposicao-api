<?php

namespace Tests\Unit;

use App\Support\Quantidade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuantidadeTest extends TestCase
{
    #[DataProvider('validas')]
    public function test_aceita_inteiros_com_e_sem_ponto_de_milhar(mixed $valor, int $esperado): void
    {
        $this->assertSame($esperado, Quantidade::parseInteiroPositivo($valor));
    }

    public static function validas(): array
    {
        return [
            'um' => ['1', 1],
            'inteiro' => ['2200', 2200],
            'ponto de milhar' => [' 2.200 ', 2200],
            'milhões' => ['1.000.000', 1000000],
            'decimais zerados' => ['2.200,00', 2200],
            'vírgula zerada' => ['15,0', 15],
            'espaço não separável' => ["2\u{00A0}200", 2200],
            'número' => [2200, 2200],
        ];
    }

    #[DataProvider('invalidas')]
    public function test_recusa_valores_invalidos(mixed $valor): void
    {
        $this->expectException(\RuntimeException::class);
        Quantidade::parseInteiroPositivo($valor);
    }

    public static function invalidas(): array
    {
        return [
            'vazio' => [''],
            'zero' => ['0'],
            'negativo' => ['-5'],
            'decimal com vírgula' => ['150,05'],
            'decimal com ponto' => ['2.5'],
            'milhar malformado' => ['22.00.0'],
            'texto' => ['abc'],
            'acima do limite' => ['2.147.483.648'],
        ];
    }

    public function test_parse_numero_le_valores_monetarios_no_formato_brasileiro(): void
    {
        $this->assertSame(1234.56, Quantidade::parseNumero('1.234,56'));
        $this->assertSame(-10.5, Quantidade::parseNumero('-10,5'));
        $this->assertSame(0.0, Quantidade::parseNumero('0'));
        $this->assertNull(Quantidade::parseNumero('abc'));
    }
}
