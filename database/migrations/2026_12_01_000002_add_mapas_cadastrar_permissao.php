<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cadastro manual de mapas (rotas) pela tela de Mapas, sem depender da importação.
 * Liberado para os mesmos perfis que já importam mapas.
 */
return new class extends Migration
{
    private const ACAO = 'mapas.cadastrar';

    public function up(): void
    {
        $grupos = DB::table('grupos')->whereIn('perfil', ['administrador', 'monitoramento'])->pluck('id');

        DB::table('grupo_permissoes')->insertOrIgnore(
            $grupos->map(fn ($grupoId) => ['grupo_id' => $grupoId, 'permissao' => self::ACAO])->all()
        );
    }

    public function down(): void
    {
        DB::table('grupo_permissoes')->where('permissao', self::ACAO)->delete();
    }
};
