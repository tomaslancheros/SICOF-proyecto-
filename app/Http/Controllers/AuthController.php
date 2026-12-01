<?php

namespace App\Http\Controllers;

use App\Models\Tarjeta;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private const CODIGO_ADMIN = 'SICOF-ADMIN-2026';

    public function showAcceso()
    {
        return view('acceso');
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($request->email));
        $user = User::where('email', $email)->first();

        if (!$user) {
            return response()->json(['ok' => false, 'msg' => 'Esa cuenta no existe. Primero regístrate.'], 422);
        }

        if (!Hash::check($request->password, $user->password)) {
            return response()->json(['ok' => false, 'msg' => 'La contraseña es incorrecta.'], 422);
        }

        Auth::login($user);
        $request->session()->regenerate();

        $redirect = $user->rol === 'admin' ? url('/admin') : url('/');

        return response()->json([
            'ok' => true,
            'redirect' => $redirect,
            'user' => [
                'id' => $user->id,
                'nombre' => $user->name,
                'email' => $user->email,
                'rol' => $user->rol,
            ],
        ]);
    }

    public function register(Request $request)
    {
       \Illuminate\Support\Facades\Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'min:3', 'max:120', 'regex:/^\p{L}+(?:[ \'-]\p{L}+)*$/u'],
            'email' => ['required', 'email', 'max:150'],
            'rol' => ['required', 'in:cliente,admin'],
            'codigo_admin' => ['nullable', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'required' => 'Completa todos los campos.',
            'nombre.regex' => 'El nombre solo puede tener letras y espacios.',
            'nombre.min' => 'El nombre debe tener mínimo 3 letras.',
            'email.email' => 'Escribe un correo válido.',
            'password.min' => 'La contraseña debe tener mínimo 8 caracteres.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
        ])->stopOnFirstFailure()->validate();
        $nombre = trim($request->nombre);
        $email = strtolower(trim($request->email));

        if ($request->rol === 'admin' && $request->codigo_admin !== self::CODIGO_ADMIN) {
            return response()->json(['ok' => false, 'msg' => 'El código de administrador no es correcto.'], 422);
        }

        if (User::where('email', $email)->exists()) {
            return response()->json(['ok' => false, 'msg' => 'Ese correo ya está registrado. Inicia sesión.'], 422);
        }

        $user = User::create([
            'name' => $nombre,
            'email' => $email,
            'password' => Hash::make($request->password),
            'rol' => $request->rol,
        ]);

        if ($user->rol === 'cliente') {
            $numero = 'SICOF ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999) . ' ' . random_int(1000, 9999);
            Tarjeta::create([
                'user_id' => $user->id,
                'numero' => $numero,
                'saldo' => 0,
            ]);
        }

        $primerNombre = explode(' ', $nombre)[0];

        return response()->json([
            'ok' => true,
            'redirect' => url('/gracias') . '?n=' . urlencode(substr($primerNombre, 0, 30)),
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'redirect' => url('/acceso')]);
        }

        return redirect('/acceso');
    }
}