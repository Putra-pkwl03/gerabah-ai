<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pengirim pesan WhatsApp lewat Fonnte.
 *
 * Dipakai webhook (balasan percakapan) dan OrderNotifier (pemberitahuan
 * otomatis ke pembeli), supaya hanya ada satu jalur keluar ke Fonnte.
 */
class FonnteClient
{
    /**
     * Kirim satu pesan. Tidak pernah melempar exception.
     *
     * @return bool true bila Fonnte menerima pesan.
     */
    public function send(string $target, string $message, ?int $inboxId = null): bool
    {
        $token = (string) config('services.fonnte.token');

        if ($token === '') {
            Log::warning('Fonnte token is not configured; message not sent.', ['target' => $target]);

            return false;
        }

        $payload = ['target' => $target, 'message' => $message];
        if ($inboxId !== null && $inboxId > 0) {
            $payload['inboxid'] = $inboxId;
        }

        try {
            $response = Http::asForm()
                ->withHeaders(['Authorization' => $token])
                ->timeout(10)
                ->post('https://api.fonnte.com/send', $payload);
        } catch (ConnectionException $exception) {
            Log::warning('Fonnte send request failed to connect.', ['exception' => $exception->getMessage()]);

            return false;
        }

        if (! $response->successful() || $response->json('status') === false || $response->json('Status') === false) {
            Log::warning('Fonnte rejected the message.', [
                'http_status' => $response->status(),
                'response' => $response->json() ?? $response->body(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Kirim ke nomor Pak Darno bila nomornya terkonfigurasi.
     */
    public function notifyAdmin(string $message): bool
    {
        $admin = app(WorkshopAssistant::class)->adminNumber();

        if ($admin === '') {
            return false;
        }

        return $this->send($admin, $message);
    }
}
