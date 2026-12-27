<?php

declare(strict_types=1);

namespace App\Filament;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Database\Eloquent\Model;

/**
 * Avatar inisial yang dibuat di aplikasi sendiri. Bawaan Filament mengirim inisial pengguna ke ui-avatars.com.
 * Hasilnya data URI, jadi aturan keamanan browser (CSP) nanti harus mengizinkan `img-src data:`.
 */
final class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        // ENT_DISALLOWED: karakter kontrol membuat SVG tidak bisa dibaca browser.
        $initials = htmlspecialchars($this->initials((string) $record->getAttribute('name')), ENT_QUOTES | ENT_XML1 | ENT_DISALLOWED, 'UTF-8');

        return 'data:image/svg+xml;base64,'.base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#52525b"/>'
            .'<text x="32" y="32" dy=".35em" text-anchor="middle" font-family="sans-serif" font-size="26" fill="#fff">'
            .$initials.'</text></svg>'
        );
    }

    /** Huruf atau angka pertama dari dua kata pertama. Tanda baca dan emoji di depan kata dilewati. */
    private function initials(string $name): string
    {
        // \p{M} adalah tanda yang menempel di huruf, misalnya aksen atau vokal Dewanagari.
        preg_match_all('/(?:^|\s)[^\p{L}\p{N}\s]*([\p{L}\p{N}]\p{M}*)/u', $name, $matches);
        $initials = implode('', array_slice($matches[1], 0, 2));

        if ($initials !== '') {
            return mb_convert_case($initials, MB_CASE_UPPER_SIMPLE, 'UTF-8');
        }

        // Tanpa huruf dan angka, misalnya hanya emoji. \X adalah satu karakter utuh menurut pembaca.
        return preg_match('/^\s*+(\X)/u', $name, $matches) === 1 ? $matches[1] : '?';
    }
}
