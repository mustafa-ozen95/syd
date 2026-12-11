<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserIdentity;
use App\Services\Identity\AccountMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Merkezde erişimi kalkan kişi BURADA DA kalmaz.
 *
 * Girişte bakmak yetmiyordu: değişiklik, kişi hiç giriş yapmadan da olur ve
 * o sırada oturumu açıksa panelde gezinmeye devam ediyordu.
 */
class CenterAccessRevokedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'identity.acik' => true,
            'identity.configured' => true,
            'identity.url' => 'https://merkez.test',
            'identity.client_id' => 'istemci',
            'identity.client_secret' => 'sir',
        ]);

        Cache::flush();
    }

    private function merkeziBagliKullanici(string $konu = 'kimlik-1'): User
    {
        $kullanici = User::factory()->yedekci()->create();

        UserIdentity::create([
            'user_id' => $kullanici->id,
            'provider' => AccountMatcher::SAGLAYICI,
            'subject' => $konu,
            'email' => 'kisi@ornek.test',
        ]);

        return $kullanici;
    }

    public function test_merkez_giremez_derse_hesap_kapanir_ve_oturum_biter(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            'identities' => ['kimlik-1' => ['status' => 'askida', 'can_enter' => false]],
        ])]);

        $this->actingAs($kullanici)->get(route('backup.index'))->assertRedirect(route('login'));

        $this->assertFalse($kullanici->fresh()->aktif);
        $this->assertGuest();
    }

    /**
     * Merkezde SİLİNEN kimlik burada da silinir; askıdaki yalnızca kapanır
     * (yukarıdaki test). Eskiden silinen de kapatılıyor ve kullanıcı
     * listesinde durmaya devam ediyordu.
     */
    public function test_merkezde_silinen_hesap_burada_da_silinir(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            'identities' => ['kimlik-1' => ['status' => 'missing', 'role' => null]],
        ])]);

        $this->artisan('identity:sync')->assertSuccessful();

        $this->assertNull($kullanici->fresh(), 'Merkezde silinen hesap burada da silinmeli.');
        $this->assertDatabaseMissing('user_identities', ['subject' => 'kimlik-1']);
        $this->assertDatabaseHas('activity_logs', ['tur' => 'kullanici_sil', 'user_id' => $kullanici->id]);
    }

    public function test_merkez_erisilemezse_kimse_atilmaz(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        /* Merkez düştüğü gün buraya girilebilmeli: "sorulamadı" ≠ "erişimi yok". */
        Http::fake(['merkez.test/api/identity-status' => Http::response('', 500)]);

        $this->actingAs($kullanici)->get(route('backup.index'))->assertOk();

        $this->assertTrue($kullanici->fresh()->aktif);
    }

    public function test_yanitta_anilmayan_kimlige_dokunulmaz(): void
    {
        $kullanici = $this->merkeziBagliKullanici();

        /* Merkez o kimliği hiç anmadıysa elimizde bilgi yok demektir. */
        Http::fake(['merkez.test/api/identity-status' => Http::response(['identities' => []])]);

        $this->actingAs($kullanici)->get(route('backup.index'))->assertOk();

        $this->assertTrue($kullanici->fresh()->aktif);
    }

    public function test_merkez_geri_acinca_hesap_da_acilir(): void
    {
        $kullanici = $this->merkeziBagliKullanici();
        $kullanici->forceFill(['aktif' => false])->save();

        Http::fake(['merkez.test/api/identity-status' => Http::response([
            /* Rol de gerekiyor: merkez "girebilir" dese bile rolü izinli olmalı. */
            'identities' => ['kimlik-1' => ['status' => 'etkin', 'can_enter' => true, 'role' => 'muhasebe']],
        ])]);

        $this->artisan('identity:sync')->assertSuccessful();

        $this->assertTrue($kullanici->fresh()->aktif);
    }

    public function test_merkeze_hic_baglanmamis_hesap_sorulmaz(): void
    {
        $kullanici = User::factory()->yedekci()->create();

        Http::fake();

        $this->actingAs($kullanici)->get(route('backup.index'))->assertOk();

        /*
         * "Hiç istek gitmesin" DENMEZ: sayfanın başka istekleri buranın
         * konusu değil. Sınamanın iddiası dar: merkezle bağı olmayan hesap
         * için MERKEZE sorulmaz.
         */
        Http::assertNotSent(fn ($istek) => str_contains($istek->url(), 'merkez.test'));
    }
}
