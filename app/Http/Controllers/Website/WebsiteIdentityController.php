<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Jobs\Website\SendPasswordRecovery;
use App\Models\User;
use App\Services\Website\WebsiteIdentity;
use App\Services\Website\WebsiteVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class WebsiteIdentityController extends Controller
{
    private function page(string $mode, array $data = [])
    {
        return response()->view('public-site.identity', $data + ['mode' => $mode])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    public function registerForm()
    {
        return $this->page('register');
    }

    public function forgotForm()
    {
        return $this->page('forgot');
    }

    public function resetForm(Request $request, string $token)
    {
        return $this->page('reset', compact('token') + ['email' => $request->query('email')]);
    }

    public function verificationForm()
    {
        return $this->page('verify');
    }

    public function register(Request $request, WebsiteIdentity $identity, WebsiteVerification $verification)
    {
        $user = $identity->register($request->all());
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('website_email_challenge', $verification->issue('email_verification', $user->email, user: $user));

        return redirect()->route('website.email.notice')->with('status', 'Cuenta creada. Verifica tu correo para completar tu registro.');
    }

    public function resend(Request $request, WebsiteVerification $verification)
    {
        if ($request->user()->email_verified_at) {
            return redirect()->route('website.portal');
        }
        $request->session()->put('website_email_challenge', $verification->issue('email_verification', $request->user()->email, user: $request->user()));

        return back()->with('status', 'Si el envío está disponible, recibirás un código temporal. Revisa tu correo.');
    }

    public function verify(Request $request, WebsiteVerification $verification, WebsiteIdentity $identity)
    {
        $request->validate(['code' => ['required', 'string', 'max:12']]);
        $id = $request->session()->get('website_email_challenge');
        $row = $id ? $verification->consume($id, $request->input('code'), 'email_verification') : null;
        abort_unless($row && (int) $row->user_id === (int) $request->user()->id, 422, 'Código inválido o vencido. Solicita uno nuevo.');
        $identity->verified($request->user());
        $request->session()->forget('website_email_challenge');

        return redirect()->route('website.portal')->with('status', 'Correo verificado. El historial existente requiere vinculación administrativa.');
    }

    public function forgot(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:255']]);
        if (app(\App\Services\Website\WebsiteMail::class)->deliverable()) {
            Password::sendResetLink(['email' => mb_strtolower(trim($data['email']))], function (User $user, string $token) {
                SendPasswordRecovery::dispatch(Crypt::encryptString(json_encode(['email' => $user->email, 'token' => $token], JSON_THROW_ON_ERROR)));
            });
        }

        return back()->with('status', 'Si existe una cuenta con ese correo, recibirás las instrucciones para recuperar el acceso.');
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:255'], 'email' => ['required', 'email:rfc'], 'password' => ['required', 'string', 'min:12', 'max:200', 'confirmed']]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        });
        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'El enlace no es válido o ya venció. Solicita uno nuevo.']);
        }

        return redirect()->route('login')->with('status', 'Contraseña actualizada. Inicia sesión nuevamente.');
    }
}
