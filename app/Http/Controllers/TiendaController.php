<?php

namespace App\Http\Controllers;

use App\Models\Categoria;
use App\Models\DetallePedido;
use App\Models\MovimientoTarjeta;
use App\Models\Notificacion;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Resena;
use App\Models\Tarjeta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TiendaController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        if (!$user) {
            return redirect('/acceso');
        }
        if ($user->rol === 'admin') {
            return redirect('/admin');
        }

        return view('index');
    }

    public function estado()
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['error' => 'No autenticado'], 401);
        }

        $tarjeta = Tarjeta::with('movimientos')->firstOrCreate(
            ['user_id' => $user->id],
            [
                'numero' => 'SICOF ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999),
                'saldo' => 0,
            ]
        );

        $categorias = Categoria::orderBy('nombre')->pluck('nombre');

        $productos = Producto::with('categoria')->orderBy('id')->get()->map(function ($p) {
            return [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'cat' => $p->categoria?->nombre ?? 'General',
                'precio' => (int) $p->precio,
                'stock' => (int) $p->stock,
                'codigo' => $p->codigo_barras ?? '',
            ];
        });

        $pedidos = Pedido::with('detalles')
            ->where('user_id', $user->id)
            ->latest()
            ->get()
            ->map(function ($ped) {
                return [
                    'id' => $ped->id,
                    'codigo' => $ped->codigo_qr,
                    'total' => (int) $ped->total,
                    'fecha' => $ped->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
                    'estado' => $ped->estado,
                    'items' => $ped->detalles->map(fn ($d) => [
                        'nombre' => $d->nombre_producto,
                        'precio' => (int) $d->precio_unitario,
                        'cant' => (int) $d->cantidad,
                    ]),
                ];
            });

        $resenas = Resena::latest()->get()->map(function ($r) {
            return [
                'id' => $r->id,
                'nombre' => $r->nombre,
                'estrellas' => (int) $r->estrellas,
                'texto' => $r->texto,
                'fecha' => $r->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
            ];
        });

        return response()->json([
            'usuario' => [
                'id' => $user->id,
                'nombre' => $user->name,
                'email' => $user->email,
                'rol' => $user->rol,
            ],
            'categorias' => $categorias,
            'productos' => $productos,
            'tarjeta' => [
                'numero' => $tarjeta->numero,
                'saldo' => (int) $tarjeta->saldo,
                'movs' => $tarjeta->movimientos->take(15)->map(fn ($m) => [
                    'tipo' => $m->tipo,
                    'monto' => (int) $m->monto,
                    'ref' => $m->referencia,
                    'fecha' => $m->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
                ]),
            ],
            'pedidos' => $pedidos,
            'resenas' => $resenas,
        ]);
    }

    public function recargar(Request $request)
    {
        $request->validate([
            'monto' => ['required', 'integer', 'min:5000', 'max:1000000'],
        ]);

        $user = Auth::user();
        $monto = (int) $request->monto;

        $tarjeta = DB::transaction(function () use ($user, $monto) {
            $t = Tarjeta::where('user_id', $user->id)->lockForUpdate()->firstOrCreate(
                ['user_id' => $user->id],
                [
                    'numero' => 'SICOF ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999),
                    'saldo' => 0,
                ]
            );

            $t->saldo = (int) $t->saldo + $monto;
            $t->save();

            MovimientoTarjeta::create([
                'tarjeta_id' => $t->id,
                'tipo' => 'recarga',
                'monto' => $monto,
                'referencia' => 'Recarga',
            ]);

            Notificacion::create([
                'tipo' => 'recarga',
                'texto' => $user->name . ' recargó $' . number_format($monto, 0, ',', '.') . ' a su tarjeta SICOF.',
                'leida' => false,
            ]);

            return $t;
        });

        return response()->json([
            'ok' => true,
            'msg' => 'Recarga exitosa: +$' . number_format($monto, 0, ',', '.'),
            'saldo' => (int) $tarjeta->saldo,
        ]);
    }

    public function pagar(Request $request)
    {
        $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.cant' => ['required', 'integer', 'min:1'],
        ]);

        $user = Auth::user();

        try {
            $resultado = DB::transaction(function () use ($user, $request) {
                $total = 0;
                $lineas = [];

                foreach ($request->items as $item) {
                    $prod = Producto::lockForUpdate()->find($item['id']);
                    if (!$prod) {
                        continue;
                    }
                    $cant = (int) $item['cant'];
                    if ($cant > $prod->stock) {
                        return [
                            'ok' => false,
                            'error' => "Solo quedan {$prod->stock} de «{$prod->nombre}». Ajusta tu carrito.",
                        ];
                    }
                    $total += (int) $prod->precio * $cant;
                    $lineas[] = ['prod' => $prod, 'cant' => $cant];
                }

                if (empty($lineas)) {
                    return ['ok' => false, 'error' => 'Tu carrito está vacío.'];
                }

                $tarjeta = Tarjeta::where('user_id', $user->id)->lockForUpdate()->firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'numero' => 'SICOF ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999),
                        'saldo' => 0,
                    ]
                );

                if ((int) $tarjeta->saldo < $total) {
                    $faltante = $total - (int) $tarjeta->saldo;
                    return [
                        'ok' => false,
                        'falta' => true,
                        'error' => 'Saldo insuficiente: te faltan $' . number_format($faltante, 0, ',', '.') . '. Recarga tu tarjeta SICOF.',
                    ];
                }

                foreach ($lineas as $l) {
                    $l['prod']->stock = (int) $l['prod']->stock - $l['cant'];
                    $l['prod']->save();
                }

                $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                do {
                    $codigo = 'SICOF-';
                    for ($i = 0; $i < 10; $i++) {
                        $codigo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
                    }
                } while (Pedido::where('codigo_qr', $codigo)->exists());

                $pedido = Pedido::create([
                    'user_id' => $user->id,
                    'codigo_qr' => $codigo,
                    'total' => $total,
                    'estado' => 'Pagado',
                    'metodo' => 'Tarjeta SICOF',
                ]);

                foreach ($lineas as $l) {
                    DetallePedido::create([
                        'pedido_id' => $pedido->id,
                        'producto_id' => $l['prod']->id,
                        'nombre_producto' => $l['prod']->nombre,
                        'precio_unitario' => $l['prod']->precio,
                        'cantidad' => $l['cant'],
                    ]);
                }

                $tarjeta->saldo = (int) $tarjeta->saldo - $total;
                $tarjeta->save();

                MovimientoTarjeta::create([
                    'tarjeta_id' => $tarjeta->id,
                    'tipo' => 'pago',
                    'monto' => $total,
                    'referencia' => $codigo,
                ]);

                $totalUnidades = array_sum(array_column($lineas, 'cant'));
                Notificacion::create([
                    'tipo' => 'pago',
                    'texto' => $user->name . ' pagó $' . number_format($total, 0, ',', '.') . " ({$totalUnidades} productos). Código {$codigo}.",
                    'leida' => false,
                    'pedido_id' => $pedido->id,
                ]);

                return [
                    'ok' => true,
                    'pedido' => [
                        'id' => $pedido->id,
                        'codigo' => $pedido->codigo_qr,
                        'total' => (int) $pedido->total,
                        'fecha' => $pedido->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
                        'estado' => $pedido->estado,
                    ],
                ];
            });

            if (!$resultado['ok']) {
                return response()->json($resultado, 422);
            }

            return response()->json($resultado);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => 'No se pudo procesar el pago.'], 500);
        }
    }

    public function crearResena(Request $request)
    {
        $request->validate([
            'nombre' => ['required', 'string', 'min:1', 'max:40'],
            'estrellas' => ['required', 'integer', 'min:1', 'max:5'],
            'texto' => ['required', 'string', 'min:10', 'max:300'],
        ]);

        $resena = Resena::create([
            'user_id' => Auth::id(),
            'nombre' => trim($request->nombre),
            'estrellas' => (int) $request->estrellas,
            'texto' => trim($request->texto),
        ]);

        return response()->json([
            'ok' => true,
            'msg' => 'Gracias, tu reseña ya está publicada.',
            'resena' => [
                'id' => $resena->id,
                'nombre' => $resena->nombre,
                'estrellas' => (int) $resena->estrellas,
                'texto' => $resena->texto,
                'fecha' => $resena->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
            ],
        ]);
    }
}