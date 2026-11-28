/**
 * Saha Takip — personel renkleri (bütün ekranlarda aynı).
 *
 * Her personel gün boyu TEK renk alır: haritadaki iğne, yol rotası, gittiği firmanın varış çipi, listedeki şerit,
 * Bugün ekranındaki yuvarlak. Renk personel numarasından hesaplanır (sunucuya / güne bağlı değil, ekranlar arası tutarlı).
 *
 * Palet 10 renk; durum renkleri kişi rengi olarak KULLANILMAZ (karışmasın):
 *   yeşil = mesaide / tamamlandı · mor = firmada · kırmızı = gecikme · gri = mesai dışı / konum yok
 */
window.ShtColors = (function () {
    'use strict';
    var PALETTE = ['#2563eb', '#ea580c', '#0d9488', '#db2777', '#ca8a04', '#0891b2', '#4338ca', '#854d0e', '#a21caf', '#1e3a8a'];
    var OFF = '#98a2b3';

    /** Personel rengi (personelId yoksa / 0: atanmamış → gri) */
    function of(personelId) {
        var id = parseInt(personelId, 10);
        return id > 0 ? PALETTE[id % PALETTE.length] : OFF;
    }

    /** Ad parçaları: parantezli ekler atılır ("TEST HEKİM (SANAL)" → TEST, HEKİM) */
    function parts(name) {
        return String(name || '').replace(/\([^)]*\)/g, ' ').trim().split(/\s+/).filter(function (x) { return x !== ''; });
    }

    /** "Ayşe Nur Kaya" → "AK" (ad + soyad baş harfi); "SİM PERSONEL 01" → "01" (numaralı sanal personel) */
    function initials(name) {
        var p = parts(name);
        if (!p.length) { return '?'; }
        var last = p[p.length - 1];
        if (/^\d+$/.test(last)) { return last.slice(-2); }
        return (p[0].charAt(0) + (p.length > 1 ? last.charAt(0) : '')).toLocaleUpperCase('tr-TR');
    }

    /** "Ayşe Nur Kaya" → "Ayşe K." (haritadaki kısa ad) */
    function shortName(name) {
        var p = parts(name);
        if (p.length < 2) { return p[0] || ''; }
        var last = p[p.length - 1];
        if (/^\d+$/.test(last)) { return p[0].charAt(0) + p[0].slice(1).toLocaleLowerCase('tr-TR') + ' ' + last; }   // "SİM PERSONEL 01" → "Sim 01"
        return p[0].charAt(0) + p[0].slice(1).toLocaleLowerCase('tr-TR') + ' ' + p[p.length - 1].charAt(0).toLocaleUpperCase('tr-TR') + '.';
    }

    /**
     * Görev simgesi (Font Awesome 5): işyeri hekimi → doktor, İSG uzmanı → baret. Yoldaysa araç (ICON_WAY).
     * job: personelin görevi ("İşyeri hekimi", "İSG uzmanı (B)") ya da rol kodu ("HEKIM" / "UZMAN").
     */
    var ICON_WAY = 'fa-car-side';
    function roleIcon(job) {
        return /hek[iİı]m|HEKIM/i.test(String(job || '')) ? 'fa-user-md' : 'fa-hard-hat';
    }

    return { PALETTE: PALETTE, OFF: OFF, of: of, initials: initials, shortName: shortName, roleIcon: roleIcon, ICON_WAY: ICON_WAY };
}());
