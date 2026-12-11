<?php

declare(strict_types=1);

namespace App\Services\Identity;

use App\Models\Role;
use App\Models\User;
use App\Models\UserIdentity;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Merkezdeki değişikliği YEREL hesaba taşır.
 *
 * NEDEN VAR: merkezde birinin hesabı askıya alınır ya da silinirse buradaki
 * kopya eskir; taşınmazsa o kişi merkeze giremediği hâlde burada erişmeye
 * devam eder. GİRİŞTE BAKMAK YETMEZ: değişiklik, kişi hiç giriş yapmadan da
 * olur.
 *
 * TEK YÖN: merkez söyler, burası uygular. Buradan merkeze hiçbir şey
 * yazılmaz; yazılsaydı iki kaynak birbirini ezerdi.
 *
 * MERKEZDE SİLİNEN BURADA DA SİLİNİR; askıya alınan ya da rolü kapsam dışına
 * çıkan yalnızca KAPATILIR. Eskiden silinen de kapatılıyordu ve merkezde
 * olmayan kişi buradaki kullanıcı listesinde durmaya devam ediyordu.
 * Denetim kaydı bundan zarar görmez: satır yapanın adını kendi üzerinde
 * taşır ve user_id yabancı anahtar değildir (bkz. denetim_kaydi_zincirlenir
 * göçü). Yöneticinin elle sildiği hesapla aynı sonuç.
 *
 * KAPIYI MERKEZ TUTAR. Hangi rolün bu panele girebileceği merkezdeki
 * İstemciler ekranında yazılı; rolü listeden çıkan kişiye merkez "giremez"
 * demeye başlar ve bu tur onu burada da kapatır.
 *
 * YETKİ ROLDEN GELİR, AYRINTISI BURADA (kardeş panellerdeki düzen):
 * merkez kişinin rolünü söyler, o rolün bu panelde ne yapabildiğini
 * buradaki yönetici Ayarlar → Roller'da belirler. Kişiye özel istisna da
 * buradadır (bkz. UserPermissionResolver).
 *
 * YÖNETİCİLİK DE DEVROLMAZ. Merkezde rol dağıtabilen biri, buradaki hiçbir
 * yöneticinin haberi olmadan kendini burada yönetici yapabilirdi.
 */
class IdentitySyncer
{
    public function __construct(private CenterClient $merkez) {}

    /**
     * Merkeze bağlı bütün hesapları eşitler.
     *
     * @return array{sorulan: int, kapatilan: int, acilan: int, silinen: int}
     */
    public function esitle(): array
    {
        $baglar = UserIdentity::with('user')
            ->where('provider', AccountMatcher::SAGLAYICI)
            ->get()
            ->filter(fn (UserIdentity $bag): bool => $bag->user !== null);

        $sayac = ['sorulan' => $baglar->count(), 'kapatilan' => 0, 'acilan' => 0, 'silinen' => 0];

        if ($baglar->isEmpty()) {
            return $sayac;
        }

        $durumlar = $this->merkez->kimlikDurumlari($baglar->pluck('subject')->all());

        foreach ($baglar as $bag) {
            /*
             * YANIT GELMEYEN KİMLİĞE DOKUNULMAZ.
             *
             * Merkez o kimliği yanıtta hiç anmadıysa elimizde bilgi yok
             * demektir; "bilmiyorum"u "yok" saymak, merkezdeki bir aksaklıkta
             * bütün kadroyu panelden atmak olurdu.
             */
            if (! isset($durumlar[$bag->subject])) {
                continue;
            }

            $sonuc = $this->uygula($bag->user, (array) $durumlar[$bag->subject]);

            $sayac['kapatilan'] += (int) $sonuc['kapatildi'];
            $sayac['acilan'] += (int) $sonuc['acildi'];
            $sayac['silinen'] += (int) ($sonuc['silindi'] ?? false);
        }

        return $sayac;
    }

    /**
     * Tek bir hesabı merkezdeki durumuna getirir.
     *
     * MERKEZ HER İKİ YÖNDE DE EZER. Yalnızca kapatsaydı, merkezde geri açılan
     * hesap burada kapalı kalır ve kimse hangisinin doğru olduğunu bilemezdi.
     *
     * @param  array{status?: string, can_enter?: bool, role?: ?string, last_logout?: ?int}  $durum
     * @return array{kapatildi: bool, acildi: bool, silindi?: bool}
     */
    public function uygula(User $kullanici, array $durum): array
    {
        /*
         * "missing" merkezin AÇIKÇA "bu kimlik yok" demesidir (silindi).
         * Yanıtta hiç anılmayan kimlik buraya gelmez (bkz. esitle): bilgi
         * yokluğu silme sebebi değildir.
         */
        if (($durum['status'] ?? null) === 'missing') {
            $this->sil($kullanici);

            return ['kapatildi' => false, 'acildi' => false, 'silindi' => true];
        }

        /*
         * "GİREBİLİR" SORAN UYGULAMAYA GÖREDİR.
         *
         * Merkez yanıtı bu panele göre veriyor: hesabın durumu açık olsa bile
         * rolü bu uygulamanın listesinde değilse "giremez" döner
         * (bkz. merkezdeki KimlikDurumuController). Panelin ayrıca kendi rol
         * listesini tutmasına gerek yok.
         */
        $girebilir = (bool) ($durum['can_enter'] ?? false);

        /*
         * ROL HER DURUMDA eşitlenir — kapalı hesabınki de.
         *
         * Atlansaydı, merkezden geri açılan bir hesap eski rolüyle açılırdı.
         * Slug'lar kardeş panellerde de aynı: merkezdeki rol burada da aynı
         * adla görünmeli. Bu, kimliğin kendisidir; yetki ayrı.
         */
        $this->roluGuncelle($kullanici, $durum['role'] ?? null);

        /* Ortak çıkış: bildirim kaybolduysa an buradan gelir (bkz. SharedLogout). */
        if (is_int($durum['last_logout'] ?? null) && ($bag = SharedLogout::bag($kullanici)) !== null) {
            SharedLogout::isle($bag, $durum['last_logout']);
        }

        if (! $girebilir && $kullanici->aktif) {
            $kullanici->forceFill(['aktif' => false])->save();

            Log::info('Merkezde erişimi kalktı, hesap kapatıldı.', [
                'kullanici' => $kullanici->email,
                'merkezdeki_durum' => (string) ($durum['status'] ?? 'bilinmiyor'),
                'merkezdeki_rol' => (string) ($durum['role'] ?? 'rolsüz'),
            ]);

            return ['kapatildi' => true, 'acildi' => false];
        }

        if ($girebilir && ! $kullanici->aktif) {
            $kullanici->forceFill(['aktif' => true])->save();

            Log::info('Merkezde erişimi geri geldi, hesap açıldı.', [
                'kullanici' => $kullanici->email,
            ]);

            return ['kapatildi' => false, 'acildi' => true];
        }

        return ['kapatildi' => false, 'acildi' => false];
    }

    /**
     * Merkezde silinen hesap buradan da silinir.
     *
     * Kayıt ÖNCE yazılır: silinen hesabın adı sonradan okunamaz. Kimlik bağı
     * ve kişiye özel yetkiler kullanıcıyla birlikte gider (cascade); açık
     * oturumu varsa ilk istekte düşer.
     */
    private function sil(User $kullanici): void
    {
        DB::transaction(function () use ($kullanici): void {
            app(ActivityRecorder::class)->kaydet(
                'kullanici_sil',
                "Merkezde silindi, hesap buradan da silindi: {$kullanici->email} · {$kullanici->name}",
                kim: $kullanici,
            );

            $kullanici->delete();
        });

        Log::info('Merkezde silindi, hesap buradan da silindi.', ['kullanici' => $kullanici->email]);
    }

    /**
     * Merkezdeki rol değiştiyse buradaki de değişir.
     *
     * Slug'lar kardeş panellerde de aynı: merkezdeki rol burada da aynı
     * adla görünmeli. Bu, kimliğin kendisidir — yetki ayrı ve kişiye
     * özeldir.
     *
     * Karşılığı olmayan slug'a DOKUNULMAZ: tanınmayan bir rolü varsayılana
     * çevirmek, kimsenin istemediği bir anda birinin kimliğini değiştirmek
     * olurdu. Yöneticilik yalnızca `identity.yonetici_devri` açıkken geçer;
     * merkezde rol dağıtabilen biri, buradaki hiçbir yöneticinin haberi
     * olmadan kendini burada da yönetici yapamamalı.
     */
    private function roluGuncelle(User $kullanici, ?string $slug): void
    {
        if (blank($slug)) {
            return;
        }

        /*
         * PANELDE ELLE VERİLEN ROLE DOKUNULMAZ.
         *
         * Bir kişi yalnızca bu panelde farklı bir rolde olabilir; merkezde
         * sıradan bir rolde olan biri burada yönetici olabilir. İşaret olmasaydı
         * yönetici rolü değiştirir, bir sonraki turda bu tur onu sessizce
         * geri alırdı.
         */
        if ($kullanici->rol_yerel) {
            return;
        }

        $rol = Role::where('slug', $slug)->first();

        if ($rol === null || $kullanici->rol_id === $rol->id) {
            return;
        }

        if ($rol->yonetici && ! config('identity.yonetici_devri')) {
            return;
        }

        $eski = $kullanici->rol?->slug ?? 'rolsüz';

        $kullanici->forceFill(['rol_id' => $rol->id])->save();

        Log::info('Merkezdeki rol buraya işlendi.', [
            'kullanici' => $kullanici->email,
            'rol' => "{$eski} → {$rol->slug}",
        ]);
    }
}
