<?php

declare(strict_types=1);

namespace App\Modules\Core\Files;

use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Enums\AccessAction;
use Generator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Throwable;

/** Mengirim isi berkas ke browser. Hak akses, keutuhan, dan pencatatannya diurus FileVault. */
final readonly class FileController
{
    public function __construct(private FileVault $vault) {}

    public function show(Request $request, string $uuid): StreamedResponse
    {
        return $this->send($request, $uuid, AccessAction::View, 'inline');
    }

    public function download(Request $request, string $uuid): StreamedResponse
    {
        return $this->send($request, $uuid, AccessAction::Download, 'attachment');
    }

    /** Header Range sengaja diabaikan: satu permintaan selalu satu catatan dan satu berkas utuh. */
    private function send(Request $request, string $uuid, AccessAction $action, string $disposition): StreamedResponse
    {
        // Laravel mengarahkan HEAD ke route GET, sehingga aksesnya akan tercatat tanpa ada isi yang dikirim.
        if ($request->isMethod('HEAD')) {
            throw new MethodNotAllowedHttpException(['GET']);
        }

        $file = $this->vault->open($uuid, $request->user(), $action);

        return new StreamedResponse($this->untilFailure($file->chunks), headers: [
            'Content-Type' => $file->type->value,
            // Membuat browser mengenali unduhan yang terpotong.
            'Content-Length' => (string) $file->size,
            'Content-Disposition' => "{$disposition}; filename=berkas-{$file->id}.{$file->type->extension()}",
            'Accept-Ranges' => 'none',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Header-nya sudah terkirim saat isi dibaca. Exception yang lolos dari sini membuat Laravel
     * menyambung halaman galat ke isi berkas yang terpotong.
     *
     * @param  iterable<int, string>  $chunks
     * @return Generator<int, string>
     */
    private function untilFailure(iterable $chunks): Generator
    {
        try {
            yield from $chunks;
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
