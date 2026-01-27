<?php

use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\Movement;

/*
|--------------------------------------------------------------------------
| AUTH & PUBLIC
|--------------------------------------------------------------------------
*/

// Login (Volt)
Volt::route('/login', 'login')->name('login');

// Logout
Route::post('/logout', function () {
    auth()->logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout');

/*
|--------------------------------------------------------------------------
| TELEGRAM WEBHOOK (PUBLIC)
|--------------------------------------------------------------------------
*/

Route::post('/telegram/webhook', function (Request $request) {
    try {
        $data = $request->all();
        Log::info('Telegram webhook received', $data);

        $message = $data['message']['text'] ?? null;
        $chatId  = $data['message']['chat']['id'] ?? null;

        if (!$message || !$chatId || !str_starts_with($message, '/start ')) {
            return response()->json(['ok' => true]);
        }

        $startParam = trim(str_replace('/start ', '', $message));
        $decoded    = base64_decode($startParam);

        if (!str_starts_with($decoded, 'user_')) {
            return response()->json(['ok' => true]);
        }

        $userId = (int) str_replace('user_', '', $decoded);
        $user   = User::find($userId);

        if (!$user) {
            return response()->json(['ok' => true]);
        }

        $user->update([
            'telegram_user_id' => (string) $chatId,
        ]);

        Http::post(
            "https://api.telegram.org/bot" . config('services.telegram-bot-api.token') . "/sendMessage",
            [
                'chat_id' => $chatId,
                'text' => "✅ *Berhasil Terhubung!*\n\nHalo {$user->name}, akun Telegram Anda telah terhubung.",
                'parse_mode' => 'Markdown',
            ]
        );

        Log::info('Telegram linked', [
            'user_id' => $userId,
            'chat_id' => $chatId,
        ]);

        return response()->json(['ok' => true]);
    } catch (\Throwable $e) {
        Log::error('Telegram webhook error', [
            'error' => $e->getMessage(),
        ]);

        return response()->json(['ok' => false], 500);
    }
})->name('telegram.webhook');

/*
|--------------------------------------------------------------------------
| AUTHENTICATED WEB (VOLT)
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    Volt::route('/', 'dashboard')->name('dashboard');

    Volt::route('/users', 'manage.users')->name('users');
    Volt::route('/parts', 'manage.parts')->name('parts');
    Volt::route('/receivings', 'part-receiving')->name('receivings');
    Volt::route('/requests', 'part-request')->name('requests');
    Volt::route('/request-list', 'request-list')->name('request-list');
    Volt::route('/stock-movements', 'stock-movements')->name('stock-movements');
    Volt::route('/telegram-settings', 'telegram-settings')->name('telegram-settings');
    Volt::route('/check-locations', 'check-locations')->name('check-locations');

});

/*
|--------------------------------------------------------------------------
| API (INTERNAL)
|--------------------------------------------------------------------------
*/

Route::prefix('api')->group(function () {

    Route::get('/movements', function (Request $request) {
        $movements = Movement::query()
            ->with('part:id,part_number')
            ->when(
                $request->part_number,
                fn ($q) =>
                    $q->whereHas(
                        'part',
                        fn ($pq) =>
                            $pq->where('part_number', 'like', '%' . $request->part_number . '%')
                    )
            )
            ->when($request->start_date, fn ($q) => $q->whereDate('created_at', '>=', $request->start_date))
            ->when($request->end_date, fn ($q) => $q->whereDate('created_at', '<=', $request->end_date))
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($m) => [
                'part_number' => $m->part->part_number ?? 'N/A',
                'date'        => $m->created_at->format('Y-m-d'),
                'time'        => $m->created_at->format('H:i:s'),
                'type'        => strtoupper($m->type),
                'qty'         => (int) $m->qty,
            ]);

        return response()->json([
            'success' => true,
            'count'   => $movements->count(),
            'data'    => $movements,
        ]);
    });

    // dipoll oleh python gateway
    Route::get('/pick-command', fn () => Cache::pull('pick_command', ''));

});

/*
|--------------------------------------------------------------------------
| DEBUG / INTERNAL COMMAND
|--------------------------------------------------------------------------
*/

Route::get('/pick/{pn}', function (string $pn) {
    Cache::put('pick_command', $pn, 5);
    return "Command sent: {$pn}";
});
