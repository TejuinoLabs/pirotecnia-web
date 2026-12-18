<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    //

    public function login()
    {
        if (Auth::check()) {
            return redirect()->to($this->homePath());
        }

        return view('auth.login');
    }

    public function loginSubmit(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::attempt($request->only('email', 'password'), $request->boolean('remember'))) {
            if (Auth::user()->status !== 'active') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                throw ValidationException::withMessages(['email' => 'La cuenta está desactivada. Solicita su reactivación.']);
            }
            $request->session()->regenerate();

            return redirect()->intended($this->homePath());
        }

        throw ValidationException::withMessages([
            'email' => 'Las credenciales no coinciden con nuestros registros.',
        ]);
    }

    private function homePath(): string
    {
        $user = Auth::user();
        if ($user && app(\App\Services\Authorization\AuthorizationService::class)->effective($user) === []) {
            return route('website.portal');
        }
        if ($user && ! app(\App\Services\Authorization\AuthorizationService::class)->allows($user, 'dashboard.view')) {
            return url('/workspace');
        }

        return route('dashboard');
    }

    public function register()
    {
        return redirect()->route('website.register');
    }

    public function registerSubmit(Request $request)
    {
        return redirect()->route('login')->withErrors(['email' => 'Para una cuenta general utiliza el registro de clientes. Las cuentas comerciales requieren autorización.']);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
