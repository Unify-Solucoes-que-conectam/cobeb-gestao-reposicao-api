<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MapasController;

Route::get('', [MapasController::class, 'index']);
Route::post('', [MapasController::class, 'store'])->middleware('can:mapas.cadastrar');
Route::get('/{mapa}', [MapasController::class, 'show']);
Route::put('/{id}', [MapasController::class, 'update'])->middleware('can:mapas.editar');

Route::get('/{id}/clientes', [MapasController::class, 'clientes']);
Route::get('/{id}/avarias', [MapasController::class, 'avarias']);
Route::put('/{id}/designar-motorista/{motorista_id}', [MapasController::class, 'designarMotorista'])->middleware('can:mapas.designar_motorista');
Route::put('/{id}/clientes', [MapasController::class, 'atualizarClientes'])->middleware('can:mapas.alterar_clientes');
