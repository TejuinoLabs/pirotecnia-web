<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Authorization\AccessInvitations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AccessInvitationController extends Controller
{
    public function show(Request $request, string $invitation, AccessInvitations $invitations)
    {
        return response()->view('auth.access-invitation', $invitations->inspect($invitation, (string) $request->query('token')))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function accept(Request $request, string $invitation, AccessInvitations $invitations)
    {
        $user = $invitations->accept($invitation, $request->all());
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect('/workspace');
    }
}
