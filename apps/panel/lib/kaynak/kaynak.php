<?php
// Bağlantı kaynağı (bir otel firması / sistem) için ortak yapı. Her kaynak aynı dört işi yapar: ara, kontrol, rezerve, iptal.
if (!defined('LX_PANEL')) { http_response_code(403); exit; }

/** Kaynaktan gelen, kullanıcıya gösterilebilir hata (şifre ya da misafir bilgisi içermez). */
class LxKaynakHata extends Exception {}

abstract class LxKaynak {
    abstract public function key(): string;
    abstract public function ad(): string;
    public function aciklama(): string { return ''; }
    /** Dışarıya (internete) istek atar mı? Atmayanlar eğitimde de çalışır. */
    public function dis(): bool { return true; }
    /** Rezervasyon otelin sistemine gönderilir mi (ext_bookings)? Sözleşme kaynağında hayır: otel fişi e-postayla gider. */
    public function gonderir(): bool { return $this->dis(); }
    /** API bilgisi alanları: key => [label, secret, required, hint, url] */
    public function alanlar(): array { return []; }
    /** Otel eşleştirmesinde karşı taraftaki kod gerekli mi, adı ne? */
    public function kod_gerekli(): bool { return true; }
    public function kod_etiketi(): string { return 'Otel kodu'; }
    public function kod_ipucu(): string { return ''; }
    /** Rezervasyonda misafir adı zorunlu mu? */
    public function isim_gerekli(): bool { return true; }
    /** Tek seferde rezerve edilebilecek en fazla oda. */
    public function en_fazla_oda(): int { return 9; }
    /** Ayarlar sayfasında görünen kısa durum notu (ör. "Firmanın dokümanı gelince son ayar"). */
    public function durum_notu(): string { return ''; }

    /** Girilmiş API bilgileri ($vals verilmezse kayıtlı olanlar). */
    public function anahtar(?array $vals = null): array {
        return $vals ?? (bg_anahtarlar()[$this->key()] ?? []);
    }

    public function hazir(?array $vals = null): bool {
        if (!$this->dis()) return true;
        $v = $this->anahtar($vals);
        foreach ($this->alanlar() as $f => $def) if (!empty($def['required']) && trim((string)($v[$f] ?? '')) === '') return false;
        return true;
    }

    public function test(): array { return ['ok' => true, 'msg' => 'Hazır.']; }

    /** @param array $links hotel_links satırları  @return array teklifler */
    abstract public function ara(array $links, array $q): array;

    /**
     * Seçilen teklifi yeniden sorar; aynı oda + pansiyon bulunursa güncel teklifi döner, yoksa null.
     * $t: imzalı teklif alanları; $link: hotel_links satırı; $q: tek odalı sorgu.
     */
    public function kontrol(array $t, array $link, array $q): ?array {
        foreach ($this->ara([$link], $q) as $o) {
            if ($o['row'] === 0 && $o['room_code'] === $t['room_code'] && $o['board'] === $t['board']) return $o;
        }
        return null;
    }

    /**
     * Otelin sistemine rezervasyon. $r: ref (bizim numaramız), qty, guests [{room_no, name, pax}], contact {email, phone}
     * Dönüş: ['state' => 'onayli'|'bekliyor', 'ext_id' => karşı taraftaki no, 'conf' => otel konfirme no]
     */
    public function rezerve(array $offer, array $link, array $q, array $r): array { throw new LxKaynakHata($this->ad() . ' rezervasyonu desteklemiyor.'); }

    /** ext_bookings satırı → ['penalty' => '...'] */
    public function iptal(array $ext): array { throw new LxKaynakHata($this->ad() . ' üzerinden iptal desteklenmiyor; otelle görüşün.'); }

    /** İşlenmekte olan rezervasyonun durumu → ['state', 'ext_id', 'conf', 'error'] */
    public function durum(array $ext): array { return ['state' => $ext['state']]; }

    /** Ortak teklif biçimi. */
    protected function teklif(array $link, int $row, array $f): array {
        return [
            'provider' => $this->key(), 'link_id' => isset($link['id']) ? (int)$link['id'] ?: null : null, 'hotel_id' => (int)$link['hotel_id'], 'row' => $row,
            'room_code' => (string)$f['room_code'], 'room_name' => (string)($f['room_name'] ?? $f['room_code']), 'room_type' => $f['room_type'] ?? null,
            'board' => $f['board'] ?? 'RO', 'currency' => $f['currency'], 'total' => round((float)$f['total'], 2),
            'nightly' => round((float)$f['total'] / max(1, (int)$f['nights']), 2),
            'qty_avail' => isset($f['qty_avail']) && $f['qty_avail'] !== null ? (int)$f['qty_avail'] : null,
            'on_request' => !empty($f['on_request']), 'refundable' => $f['refundable'] ?? null,
            'free_cancel_until' => $f['free_cancel_until'] ?? null, 'cancel_text' => $f['cancel_text'] ?? null,
            'info' => $f['info'] ?? null, 'book_data' => $f['book_data'] ?? null,
        ];
    }
}
