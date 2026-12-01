<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Registro de avarias pelo painel (quando o app do motorista não está disponível).
 * - registrado_por_id: usuário do painel que registrou a avaria em nome do motorista
 * - observacao: registro de quem fez a troca + observação livre do usuário
 * - ação "avarias.registrar_painel" para administradores e monitoramento
 * - menu "Registrar Avaria" logo abaixo de "Avarias"
 */
return new class extends Migration
{
    private const ROTA = '/admin/avarias/registrar';
    private const ACAO = 'avarias.registrar_painel';
    private const PERFIS = ['administrador', 'monitoramento'];

    public function up(): void
    {
        Schema::table('avarias', function (Blueprint $table) {
            $table->foreignUuid('registrado_por_id')->nullable()->after('motorista_id')->constrained('usuarios')->nullOnDelete();
            $table->text('observacao')->nullable()->after('motivo_reprovacao');
        });

        $grupos = DB::table('grupos')->whereIn('perfil', self::PERFIS)->pluck('id');

        DB::table('grupo_permissoes')->insertOrIgnore(
            $grupos->map(fn ($grupoId) => ['grupo_id' => $grupoId, 'permissao' => self::ACAO])->all()
        );

        if (!DB::table('menus')->where('rota', self::ROTA)->exists()) {
            $ordemAvarias = (int) (DB::table('menus')->whereNull('menu_pai_id')->where('rota', '/admin/avarias')->value('ordem') ?? 1);

            // abre espaço logo abaixo de "Avarias"
            DB::table('menus')->whereNull('menu_pai_id')->where('ordem', '>', $ordemAvarias)->increment('ordem');

            $menuId = (string) Str::uuid();
            DB::table('menus')->insert([
                'id' => $menuId, 'titulo' => 'Registrar Avaria', 'icone' => 'ClipboardPlus',
                'rota' => self::ROTA, 'ordem' => $ordemAvarias + 1, 'menu_pai_id' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            DB::table('grupo_menus')->insertOrIgnore(
                $grupos->map(fn ($grupoId) => ['grupo_id' => $grupoId, 'menu_id' => $menuId])->all()
            );
        }
    }

    public function down(): void
    {
        $menu = DB::table('menus')->where('rota', self::ROTA)->first();
        if ($menu) {
            DB::table('grupo_menus')->where('menu_id', $menu->id)->delete();
            DB::table('menus')->where('id', $menu->id)->delete();
            DB::table('menus')->whereNull('menu_pai_id')->where('ordem', '>', $menu->ordem)->decrement('ordem');
        }

        DB::table('grupo_permissoes')->where('permissao', self::ACAO)->delete();

        Schema::table('avarias', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registrado_por_id');
            $table->dropColumn('observacao');
        });
    }
};
