<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ProductoApiController extends Controller
{
    private function listaProductos(): array
    {
        return Cache::rememberForever('api_productos', function () {
            return [
                ['id' => 1, 'nombre' => 'Plátano hartón (kg)', 'cat' => 'Frutas y verduras', 'precio' => 3200, 'stock' => 80, 'codigo' => '7701000000018'],
                ['id' => 2, 'nombre' => 'Leche entera 1 L', 'cat' => 'Lácteos', 'precio' => 4300, 'stock' => 120, 'codigo' => '7701000000025'],
                ['id' => 3, 'nombre' => 'Arroz 500 g', 'cat' => 'Despensa', 'precio' => 2900, 'stock' => 200, 'codigo' => '7701000000032'],
                ['id' => 4, 'nombre' => 'Café molido 250 g', 'cat' => 'Despensa', 'precio' => 11500, 'stock' => 60, 'codigo' => '7701000000049'],
            ];
        });
    }

    public function index(): JsonResponse
    {
        return response()->json($this->listaProductos());
    }

    public function store(Request $request): JsonResponse
    {
        $items = $this->listaProductos();
        $nuevo = [
            'id' => time(),
            'nombre' => (string) $request->input('nombre', 'Producto'),
            'cat' => (string) $request->input('cat', 'Despensa'),
            'precio' => (int) $request->input('precio', 0),
            'stock' => (int) $request->input('stock', 0),
            'codigo' => (string) $request->input('codigo', ''),
        ];
        $items[] = $nuevo;
        Cache::forever('api_productos', $items);

        return response()->json(['ok' => true, 'data' => $nuevo], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $items = array_map(function ($p) use ($request, $id) {
            if ((string) $p['id'] === $id) {
                return array_merge($p, $request->only(['nombre', 'cat', 'precio', 'stock', 'codigo']));
            }

            return $p;
        }, $this->listaProductos());

        Cache::forever('api_productos', $items);

        return response()->json(['ok' => true]);
    }

    public function destroy(string $id): JsonResponse
    {
        $items = array_values(array_filter(
            $this->listaProductos(),
            fn($p) => (string) $p['id'] !== $id
        ));

        Cache::forever('api_productos', $items);

        return response()->json(['ok' => true]);
    }

    public function pedidos(): JsonResponse
    {
        return response()->json(Cache::get('api_pedidos', []));
    }

    public function crearPedido(Request $request): JsonResponse
    {
        $pedidos = Cache::get('api_pedidos', []);
        $fecha = (string) $request->input('fecha', now()->toDateString());
        $items = $request->input('items', []);
        $total = (int) $request->input('total', 0);

        if ($total <= 0 && is_array($items)) {
            foreach ($items as $it) {
                $cant = (int) ($it['cantidad'] ?? $it['unidades'] ?? 1);
                $prec = (int) ($it['precio'] ?? 0);
                $total += $cant * $prec;
            }
        }

        $pedido = [
            'id' => time() . rand(10, 99),
            'codigo' => 'SICOF-' . strtoupper(Str::random(10)),
            'cliente' => (string) $request->input('cliente', 'Cliente'),
            'fecha' => $fecha,
            'total' => $total,
            'items' => is_array($items) ? $items : [],
            'estado' => 'Pagado',
        ];

        array_unshift($pedidos, $pedido);
        Cache::forever('api_pedidos', $pedidos);

        return response()->json(['ok' => true, 'pedido' => $pedido], 201);
    }
}   