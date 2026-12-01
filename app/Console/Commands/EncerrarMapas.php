<?php

namespace App\Console\Commands;

use App\Models\Mapa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Encerra os mapas (rotas) cuja data de entrega já passou.
 * Roda às 00h: a rota de ontem deixa de aparecer para o motorista.
 * O motorista_id é mantido para o histórico (avarias continuam mostrando a rota).
 */
class EncerrarMapas extends Command
{
    protected $signature = 'mapas:encerrar';

    protected $description = 'Encerra as rotas (mapas) com data de entrega vencida';

    public function handle(): int
    {
        // o status segue a data de entrega: encerra os mapas cuja entrega já passou
        $total = Mapa::query()
            ->whereNull('encerrado_em')
            ->whereDate('data_entrega', '<', today())
            ->update(['encerrado_em' => now()]);

        Log::info('[mapas:encerrar] Rotas encerradas.', ['total' => $total]);
        $this->info("{$total} rota(s) encerrada(s).");

        return self::SUCCESS;
    }
}
