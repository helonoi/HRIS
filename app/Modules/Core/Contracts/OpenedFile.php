<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/** Berkas yang sudah boleh dibaca: haknya diperiksa, isinya utuh, dan aksesnya tercatat. */
final readonly class OpenedFile
{
    /** @param  iterable<int, string>  $chunks  Isi asli per potongan. Hanya bisa diiterasi sekali. */
    public function __construct(public int $id, public FileType $type, public int $size, public iterable $chunks) {}
}
