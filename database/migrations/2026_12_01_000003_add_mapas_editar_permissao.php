<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Edição de mapas (filial, data de entrega, placa e motorista) pela tela de Mapas.
 * Liberada para os mesmos perfis que já cadastram mapas.
 */
return new class extends Migration
{
    private const ACAO = 'mapas.editar';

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
