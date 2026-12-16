<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/cupon', function () {
    return view('cupon');
});

Route::get('/admin', function () {
    return redirect(rtrim(env('ADMIN_API_URL', 'https://administrativo.julls.net'), '/'));
});

Route::get('/presupuesto', function () {
    return view('presupuesto');
});

Route::get('/Obsequios', function () {
    return view('obsequios');
});

Route::get('/obsequios', function () {
    return redirect('/Obsequios');
});

Route::get('/menu', [\App\Http\Controllers\PosController::class, 'index']);

Route::get('/pos', [\App\Http\Controllers\PosController::class, 'index']);

// API para el POS / inventario
Route::prefix('api/pos')->group(function () {
    Route::get('/catalog', [\App\Http\Controllers\PosController::class, 'catalog']);
    Route::get('/products', [\App\Http\Controllers\PosController::class, 'products']);
    Route::get('/categories', [\App\Http\Controllers\PosController::class, 'categories']);
    Route::get('/orders', [\App\Http\Controllers\PosController::class, 'orders']);
    Route::get('/orders/{order}', [\App\Http\Controllers\PosController::class, 'showOrder']);
    Route::post('/orders', [\App\Http\Controllers\PosController::class, 'storeOrder']);
    Route::post('/orders/{order}/payments', [\App\Http\Controllers\PosController::class, 'storePayment']);
    Route::post('/orders/{order}/status', [\App\Http\Controllers\PosController::class, 'updateOrderStatus']);
    Route::post('/orders/{order}/approve', [\App\Http\Controllers\PosController::class, 'approveOrder']);
    Route::post('/orders/{order}/reject', [\App\Http\Controllers\PosController::class, 'rejectOrder']);
});

// API CRUD para productos (admin)
Route::prefix('api/products')->group(function () {
    Route::get('/', [\App\Http\Controllers\ProductController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\ProductController::class, 'store']);
    Route::put('/{product}', [\App\Http\Controllers\ProductController::class, 'update']);
    Route::delete('/{product}', [\App\Http\Controllers\ProductController::class, 'destroy']);
});

// API para el presupuesto: se gestiona en el admin (julls-orden-de-pago);
// se guarda una copia local como respaldo si el admin no está disponible.
Route::get('/api/presupuesto', function () {
    try {
        $base = rtrim(env('ADMIN_API_URL', 'http://localhost:8001'), '/');
        $res = Http::timeout(5)->get("{$base}/api/store/presupuesto");
        if ($res->successful() && $res->json() !== null) {
            Storage::disk('local')->put('presupuesto.json', json_encode($res->json()));
            return response()->json($res->json());
        }
    } catch (\Throwable $e) {
        // Admin no disponible: se usa la copia local
    }

    if (Storage::disk('local')->exists('presupuesto.json')) {
        return response()->json(json_decode(Storage::disk('local')->get('presupuesto.json'), true));
    }
    return response()->json(null);
});

Route::post('/api/presupuesto', function (Request $request) {
    $data = $request->validate(['data' => 'required|array']);
    Storage::disk('local')->put('presupuesto.json', json_encode($data['data']));
    return response()->json(['ok' => true]);
});

Route::post('/api/upload-image', function (Request $request) {
    $request->validate(['image' => 'required|image|max:5120']);
    $file = $request->file('image');
    $name = 'product_' . time() . '.' . $file->getClientOriginalExtension();
    $file->move(public_path(), $name);
    return response()->json(['url' => '/' . $name]);
});

// Venta del POS: se reenvía al sistema admin (julls-orden-de-pago),
// que es quien guarda la orden y descuenta el inventario.
Route::post('/api/store/order', function (Request $request) {
    try {
        $base = rtrim(env('ADMIN_API_URL', 'http://localhost:8001'), '/');
        $res = Http::timeout(10)->post("{$base}/api/store/orders", $request->all());

        if ($res->successful()) {
            return response()->json($res->json(), $res->status());
        }

        return response()->json([
            'ok' => false,
            'error' => 'El sistema admin rechazó la venta.',
            'detail' => $res->json(),
        ], $res->status() ?: 502);
    } catch (\Throwable $e) {
        return response()->json([
            'ok' => false,
            'error' => 'No se pudo conectar con el sistema admin. Verifica que esté corriendo en ' . env('ADMIN_API_URL', 'http://localhost:8001'),
        ], 502);
    }
});

// Registro/login de clientes de la tienda: se reenvían al sistema admin.
foreach (['clients/register', 'clients/login', 'coupons'] as $adminPath) {
    Route::post("/api/store/{$adminPath}", function (Request $request) use ($adminPath) {
        try {
            $base = rtrim(env('ADMIN_API_URL', 'http://localhost:8001'), '/');
            $res = Http::timeout(10)->post("{$base}/api/store/{$adminPath}", $request->all());

            return response()->json(
                $res->json() ?? ['ok' => false, 'error' => 'Respuesta inválida del sistema admin.'],
                $res->status() ?: 502
            );
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => 'No se pudo conectar con el sistema admin. Verifica que esté corriendo en ' . env('ADMIN_API_URL', 'http://localhost:8001'),
            ], 502);
        }
    });
}

// Buscar cliente por cédula (autocompletar en caja): proxy al admin.
Route::get('/api/store/clients/lookup', function (Request $request) {
    try {
        $base = rtrim(env('ADMIN_API_URL', 'http://localhost:8001'), '/');
        $res = Http::timeout(5)->get("{$base}/api/store/clients/lookup", [
            'cedula' => $request->query('cedula'),
        ]);
        return response()->json($res->json() ?? ['ok' => false], $res->status() ?: 502);
    } catch (\Throwable $e) {
        return response()->json(['ok' => false, 'client' => null], 502);
    }
});

// API genérica para datos de la tienda
// 'products' y 'clients' se alimentan del sistema admin (julls-orden-de-pago);
// se guarda una copia local como respaldo si el admin no está disponible.
foreach (['products', 'clients', 'categories', 'orders', 'footer', 'banner', 'delivery-zones', 'factura-config'] as $key) {
    Route::get("/api/store/{$key}", function () use ($key) {
        $file = "{$key}.json";

        if (in_array($key, ['products', 'clients', 'categories', 'delivery-zones', 'factura-config'])) {
            try {
                $base = rtrim(env('ADMIN_API_URL', 'http://localhost:8001'), '/');
                $res = Http::timeout(5)->get("{$base}/api/store/{$key}");
                if ($res->ok() && is_array($res->json())) {
                    Storage::disk('local')->put($file, json_encode($res->json()));
                    return response()->json($res->json());
                }
            } catch (\Throwable $e) {
                // Admin no disponible: se usa la copia local
            }
        }

        if (Storage::disk('local')->exists($file)) {
            return response()->json(json_decode(Storage::disk('local')->get($file), true));
        }
        return response()->json(null);
    });

    Route::post("/api/store/{$key}", function (Request $request) use ($key) {
        $data = $request->input('data');
        Storage::disk('local')->put("{$key}.json", json_encode($data));
        return response()->json(['ok' => true]);
    });
}

// API para el footer (legacy)
Route::get('/api/footer', function () {
    if (Storage::disk('local')->exists('footer.json')) {
        return response()->json(json_decode(Storage::disk('local')->get('footer.json'), true));
    }
    return response()->json(null);
});

Route::post('/api/footer', function (Request $request) {
    $data = $request->validate(['data' => 'required|array']);
    Storage::disk('local')->put('footer.json', json_encode($data['data']));
    return response()->json(['ok' => true]);
});

// Correo de cumpleaños para Joel Lopez
Route::get('/cumpleanos/preview', function () {
    return new \App\Mail\BirthdayMail('Joel Lopez');
});

Route::get('/cumpleanos/enviar', function () {
    try {
        \Illuminate\Support\Facades\Mail::to("jlopez@julls.net")->cc("jlopez@sncpharma.com")
            ->send(new \App\Mail\BirthdayMail('Joel Lopez'));
        return response()->json(['ok' => true, 'mensaje' => 'Correo enviado a jlopez@julls.net y jlopez@sncpharma.com']);
    } catch (\Throwable $e) {
        return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
});
