<?php

use App\Modules\Core\ValueObjects\Rupiah;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Core\ModelUjiRupiah;

beforeEach(function () {
    Schema::create('uji_rupiah', function (Blueprint $table) {
        $table->temporary();
        $table->id();
        $table->bigInteger('nominal')->nullable();
    });
});

it('menyimpan dan membaca kembali kolom bigint', function (int $nilai) {
    $dariObjek = ModelUjiRupiah::create(['nominal' => Rupiah::of($nilai)]);
    $dariInt = ModelUjiRupiah::create(['nominal' => $nilai]);

    expect($dariObjek->fresh()->nominal)->toBeInstanceOf(Rupiah::class)
        ->and($dariObjek->fresh()->nominal->toInt())->toBe($nilai)
        ->and($dariInt->nominal)->toBeInstanceOf(Rupiah::class)
        ->and($dariInt->fresh()->nominal->toInt())->toBe($nilai)
        ->and(DB::table('uji_rupiah')->where('nominal', $nilai)->count())->toBe(2);
})->with([0, -2_500, 7_500_000, 2_147_483_648, 5_000_000_000, PHP_INT_MAX, PHP_INT_MIN]);

it('membaca angka yang dikembalikan driver sebagai string', function () {
    ModelUjiRupiah::create(['nominal' => 5_000_000_000]);

    $model = ModelUjiRupiah::query()->selectRaw('id, nominal::text as nominal')->sole();

    expect($model->getRawOriginal('nominal'))->toBe('5000000000')
        ->and($model->nominal->toInt())->toBe(5_000_000_000);

    $model->nominal = Rupiah::of(5_000_000_000);
    expect($model->isDirty())->toBeFalse();
});

it('mempertahankan null', function () {
    $model = ModelUjiRupiah::create(['nominal' => null]);
    expect($model->fresh()->nominal)->toBeNull();

    $model->update(['nominal' => 1_000]);
    $model->update(['nominal' => null]);
    expect($model->fresh()->nominal)->toBeNull();
});

it('menolak menulis selain Rupiah, int, atau null', function (mixed $nilai) {
    try {
        new ModelUjiRupiah(['nominal' => $nilai]);
        $this->fail('Seharusnya melempar exception.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('nominal')->not->toContain('98765');
    }
})->with([98765.5, 98765.0, '98765', '98765.50', true]);

it('menolak membaca angka berdesimal', function () {
    $model = new ModelUjiRupiah()->setRawAttributes(['nominal' => '98765.50']);

    expect(fn () => $model->nominal)->toThrow(InvalidArgumentException::class);
});

it('menghasilkan bilangan bulat di JSON model', function () {
    $model = ModelUjiRupiah::create(['nominal' => 5_000_000_000]);

    expect($model->fresh()->toJson())->toBe('{"id":'.$model->id.',"nominal":5000000000}');
});
