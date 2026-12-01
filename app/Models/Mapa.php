<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Mapa extends Model
{
    use HasUuids;

    protected $table = 'mapas';

    public $timestamps = true;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'codigo',
        'filial_id',
        'motorista_id',
        'designado_em',
        'encerrado_em',
        'data_entrega',
        'placa'
    ];

    protected $casts = [
        'designado_em' => 'datetime',
        'encerrado_em' => 'datetime',
    ];

    /**
     * Rota em andamento: com motorista, entrega hoje e ainda não encerrada.
     * O status segue a data de entrega: às 00h do dia seguinte a rota é encerrada
     * (comando "mapas:encerrar"); a checagem por data garante a regra mesmo que a rotina atrase.
     */
    public function scopeAtivos(Builder $query): Builder
    {
        return $query
            ->whereNotNull('motorista_id')
            ->whereNull('encerrado_em')
            ->whereDate('data_entrega', today());
    }

    /** Vincula o motorista ao mapa, (re)abrindo a rota. */
    public function designar(?string $motoristaId): void
    {
        $this->motorista_id = $motoristaId;
        $this->designado_em = $motoristaId ? now() : null;
        $this->encerrado_em = null;
    }

    /**
     * Ajusta o encerramento conforme a data de entrega (usado ao editar o mapa):
     * entrega já passou => encerrado; entrega hoje ou futura => rota reaberta.
     */
    public function sincronizarEncerramento(): void
    {
        $dataEntrega = substr((string) $this->data_entrega, 0, 10);

        if ($dataEntrega < today()->toDateString()) {
            $this->encerrado_em ??= now();
        } else {
            $this->encerrado_em = null;
        }
    }

    /**
     * nao_designado | agendado | em_andamento | encerrado — calculado pela data de entrega:
     * - entrega passou (ou rota encerrada): encerrado
     * - sem motorista: nao_designado
     * - entrega hoje: em_andamento
     * - entrega futura: agendado
     */
    public function getStatusAttribute(): string
    {
        $dataEntrega = substr((string) $this->data_entrega, 0, 10);
        $hoje = today()->toDateString();

        if ($this->encerrado_em || $dataEntrega < $hoje) {
            return 'encerrado';
        }

        if (!$this->motorista_id) {
            return 'nao_designado';
        }

        return $dataEntrega === $hoje ? 'em_andamento' : 'agendado';
    }

    public function motorista()
    {
        return $this->belongsTo(Motorista::class, 'motorista_id');
    }

    public function clientes()
    {
        return $this->hasMany(ClientesMapa::class, 'mapa_id');
    }

    public function filial()
    {
        return $this->belongsTo(Filial::class, 'filial_id');
    }
}
