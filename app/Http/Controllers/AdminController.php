<?php

namespace App\Http\Controllers;

use App\Models\Categoria;
use App\Models\Notificacion;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Tarjeta;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        if (!$user) {
            return redirect('/acceso');
        }
        if ($user->rol !== 'admin') {
            return redirect('/');
        }

        return view('admin');
    }

    public function panel()
    {
        $user = Auth::user();
        if (!$user || $user->rol !== 'admin') {
            return response()->json(['error' => 'No autorizado'], 403);
        }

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

        $pedidos = Pedido::with(['user', 'detalles'])->latest()->get()->map(function ($o) {
            return [
                'id' => $o->id,
                'fecha' => $o->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
                'cliente' => $o->user?->name ?? 'Cliente',
                'email' => $o->user?->email ?? '',
                'total' => (int) $o->total,
                'codigo' => $o->codigo_qr,
                'estado' => $o->estado,
                'items' => $o->detalles->map(fn ($d) => [
                    'cant' => (int) $d->cantidad,
                    'nombre' => $d->nombre_producto,
                ]),
            ];
        });

        $notifs = Notificacion::latest()->get()->map(fn ($n) => [
            'id' => $n->id,
            'tipo' => $n->tipo,
            'texto' => $n->texto,
            'leida' => (bool) $n->leida,
            'fecha' => $n->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
        ]);

        $usuarios = User::with('tarjeta')->orderBy('id')->get()->map(function ($u) {
            return [
                'id' => $u->id,
                'nombre' => $u->name,
                'email' => $u->email,
                'rol' => $u->rol,
                'saldo' => $u->rol === 'admin' ? null : (int) ($u->tarjeta?->saldo ?? 0),
                'creado' => $u->created_at?->timestamp * 1000 ?? now()->timestamp * 1000,
            ];
        });

        $saldosTarjetas = (int) Tarjeta::sum('saldo');
        $ventasTotales = (int) Pedido::sum('total');
        $clientesCount = User::where('rol', '!=', 'admin')->count();
        $bajoStockCount = Producto::where('stock', '<', 30)->count();

        return response()->json([
            'admin' => [
                'id' => $user->id,
                'nombre' => $user->name,
                'email' => $user->email,
            ],
            'categorias' => Categoria::orderBy('nombre')->pluck('nombre'),
            'resumen' => [
                'productos' => $productos->count(),
                'pedidos' => $pedidos->count(),
                'ventas' => $ventasTotales,
                'clientes' => $clientesCount,
                'saldo_tarjetas' => $saldosTarjetas,
                'stock_bajo' => $bajoStockCount,
            ],
            'productos' => $productos,
            'pedidos' => $pedidos,
            'notificaciones' => $notifs,
            'sin_leer' => Notificacion::where('leida', false)->count(),
            'usuarios' => $usuarios,
        ]);
    }

    public function guardarProducto(Request $request)
    {
        $request->validate([
            'id' => ['nullable', 'integer'],
            'nombre' => ['required', 'string', 'min:2', 'max:60'],
            'cat' => ['required', 'string', 'max:60'],
            'precio' => ['required', 'integer', 'min:1'],
            'stock' => ['required', 'integer', 'min:0'],
            'codigo' => ['nullable', 'regex:/^\d{8,14}$/'],
        ], [
            'codigo.regex' => 'El código de barras debe tener entre 8 y 14 números.',
        ]);

        $id = $request->id ? (int) $request->id : null;
        $codigo = $request->codigo ? trim($request->codigo) : null;

        if ($codigo) {
            $dup = Producto::where('codigo_barras', $codigo)
                ->when($id, fn ($q) => $q->where('id', '!=', $id))
                ->exists();
            if ($dup) {
                return response()->json(['ok' => false, 'msg' => 'Ese código de barras ya pertenece a otro producto.'], 422);
            }
        }

        $categoria = Categoria::firstOrCreate(['nombre' => trim($request->cat)]);

        if ($id) {
            $prod = Producto::find($id);
            if (!$prod) {
                return response()->json(['ok' => false, 'msg' => 'Producto no encontrado.'], 404);
            }
            $prod->update([
                'nombre' => trim($request->nombre),
                'categoria_id' => $categoria->id,
                'precio' => (int) $request->precio,
                'stock' => (int) $request->stock,
                'codigo_barras' => $codigo,
            ]);
            return response()->json(['ok' => true, 'msg' => 'Producto actualizado.']);
        }

        Producto::create([
            'nombre' => trim($request->nombre),
            'categoria_id' => $categoria->id,
            'precio' => (int) $request->precio,
            'stock' => (int) $request->stock,
            'codigo_barras' => $codigo,
        ]);

        return response()->json(['ok' => true, 'msg' => 'Producto agregado.']);
    }

    public function eliminarProducto(int $id)
    {
        $prod = Producto::find($id);
        if (!$prod) {
            return response()->json(['ok' => false, 'msg' => 'Producto no encontrado.'], 404);
        }
        $prod->delete();
        return response()->json(['ok' => true, 'msg' => 'Producto eliminado.']);
    }

    public function validarQr(Request $request)
    {
        $request->validate([
            'codigo' => ['required', 'string'],
        ]);

        $codigo = strtoupper(trim($request->codigo));

        $res = DB::transaction(function () use ($codigo) {
            $pedido = Pedido::with(['user', 'detalles'])->where('codigo_qr', $codigo)->lockForUpdate()->first();

            if (!$pedido) {
                return ['ok' => false, 'msg' => 'QR no válido: no existe ningún pedido con ese código.'];
            }

            if ($pedido->estado === 'Verificado') {
                $fechaUso = $pedido->verificado_at?->format('d/m/Y H:i') ?? 'anteriormente';
                return ['ok' => false, 'msg' => "Este QR ya fue usado el {$fechaUso}."];
            }

            $pedido->estado = 'Verificado';
            $pedido->verificado_at = now();
            $pedido->save();

            $unidades = $pedido->detalles->sum('cantidad');
            $clienteNombre = $pedido->user?->name ?? 'Cliente';
            $totalFmt = '$' . number_format((int) $pedido->total, 0, ',', '.');

            return [
                'ok' => true,
                'msg' => "QR válido: {$clienteNombre} · {$unidades} productos · {$totalFmt}. Puede salir.",
            ];
        });

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function leerNotificaciones()
    {
        Notificacion::where('leida', false)->update(['leida' => true]);
        return response()->json(['ok' => true]);
    }

    public function eliminarUsuario(int $id)
    {
        if ($id === Auth::id()) {
            return response()->json(['ok' => false, 'msg' => 'No puedes eliminar tu propia cuenta.'], 422);
        }

        $user = User::find($id);
        if (!$user) {
            return response()->json(['ok' => false, 'msg' => 'Usuario no encontrado.'], 404);
        }

        $user->delete();
        return response()->json(['ok' => true]);
    }
}