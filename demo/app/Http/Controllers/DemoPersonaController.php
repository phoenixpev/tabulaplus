<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DemoPersonaRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class DemoPersonaController extends Controller
{
    public function store(DemoPersonaRequest $request): RedirectResponse
    {
        $persona = $request->persona();

        if ($persona === 'guest') {
            Auth::logout();
            $request->session()->put('demo.persona', 'guest');
            $request->session()->regenerateToken();

            return redirect()->back(status: 303, fallback: route('orders.index'));
        }

        $email = "{$persona}@tabula.test";
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            throw ValidationException::withMessages([
                'persona' => ["Demo persona user [{$email}] has not been seeded."],
            ]);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('demo.persona', $persona);

        return redirect()->back(status: 303, fallback: route('orders.index'));
    }
}
