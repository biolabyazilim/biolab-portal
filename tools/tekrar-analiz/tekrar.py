"""LabAsistan User Log'unu indirir ve tekrar test adaylarını Excel raporuna döker.

    tekrar.bat                        LabAsistan'da "Bul F2" + "Excel" yapar, indirileni analiz eder
    tekrar.bat analiz [dosya.xls]     yalnız analiz (dosya verilmezse İndirilenler'deki en yeni userlog*)

Önce LabAsistan'da "Sistemlog izle" ekranı açık, "User Log" sekmesi seçili, tarih aralığı istenen gün,
Örnek No / Kullanıcı / İşlem kutuları boş olmalı. Ek paket gerekmez.
"""
import collections, ctypes, ctypes.wintypes as W, datetime, glob, json, os, re, sys, time, winsound, zipfile
from xml.sax.saxutils import escape

import xlsoku


# ---------------------------------------------------------------- ekran otomasyonu

user32 = ctypes.windll.user32 if os.name == 'nt' else None


class KEYBDINPUT(ctypes.Structure):
    _fields_ = [('wVk', W.WORD), ('wScan', W.WORD), ('dwFlags', W.DWORD), ('time', W.DWORD), ('extra', ctypes.c_size_t)]


class MOUSEINPUT(ctypes.Structure):
    _fields_ = [('dx', W.LONG), ('dy', W.LONG), ('data', W.DWORD), ('dwFlags', W.DWORD), ('time', W.DWORD), ('extra', ctypes.c_size_t)]


class _U(ctypes.Union):
    _fields_ = [('ki', KEYBDINPUT), ('mi', MOUSEINPUT)]


class INPUT(ctypes.Structure):
    _fields_ = [('type', W.DWORD), ('u', _U)]


GEZ = ctypes.WINFUNCTYPE(W.BOOL, W.HWND, W.LPARAM) if os.name == 'nt' else None


def hazirla():
    user32.SetProcessDPIAware()
    user32.EnumWindows.argtypes = [GEZ, W.LPARAM]
    user32.EnumChildWindows.argtypes = [W.HWND, GEZ, W.LPARAM]
    user32.GetWindowTextW.argtypes = user32.GetClassNameW.argtypes = [W.HWND, W.LPWSTR, ctypes.c_int]
    user32.GetWindowRect.argtypes = [W.HWND, ctypes.POINTER(W.RECT)]
    for f in (user32.IsWindowVisible, user32.IsIconic, user32.SetForegroundWindow, user32.IsHungAppWindow):
        f.argtypes = [W.HWND]
    user32.ShowWindow.argtypes = [W.HWND, ctypes.c_int]
    user32.WindowFromPoint.argtypes, user32.WindowFromPoint.restype = [W.POINT], W.HWND
    user32.GetForegroundWindow.restype = W.HWND


def yazi(f, h):
    b = ctypes.create_unicode_buffer(300)
    f(h, b, 300)
    return b.value


def pencereler(ust=None):
    """Görünen ana pencereler ya da bir pencerenin görünen alt öğeleri."""
    bulunan = []

    def al(h, _):
        if user32.IsWindowVisible(h):
            bulunan.append(h)
        return True

    if ust:
        user32.EnumChildWindows(ust, GEZ(al), 0)
    else:
        user32.EnumWindows(GEZ(al), 0)
    return bulunan


def dugmeler():
    """LabAsistan penceresi ve üzerindeki "Bul F2" / "Excel" düğmeleri (yazısından bulunur)."""
    for ana in pencereler():
        if 'labasistan' not in yazi(user32.GetWindowTextW, ana).lower():
            continue
        alt = {yazi(user32.GetWindowTextW, h).strip(): h for h in pencereler(ana)}
        if 'Bul F2' in alt and 'Excel' in alt:
            return ana, alt['Bul F2'], alt['Excel']
    raise SystemExit('LabAsistan\'da "Sistemlog izle" ekranı bulunamadı. Ekranı açıp tekrar çalıştırın.')


def tikla(dugme):
    r = W.RECT()
    user32.GetWindowRect(dugme, ctypes.byref(r))
    x, y = (r.left + r.right) // 2, (r.top + r.bottom) // 2
    user32.SetCursorPos(x, y)
    time.sleep(0.3)
    if user32.WindowFromPoint(W.POINT(x, y)) != dugme:
        raise SystemExit('DURDU: düğmenin önünde başka bir pencere var, tıklanmadı.')
    for f in (2, 4):
        i = INPUT(0, _U(mi=MOUSEINPUT(0, 0, 0, f, 0, 0)))
        user32.SendInput(1, ctypes.byref(i), ctypes.sizeof(i))


def gonder(vk=0, scan=0, flags=0):
    i = INPUT(1, _U(ki=KEYBDINPUT(vk, scan, flags, 0, 0)))
    user32.SendInput(1, ctypes.byref(i), ctypes.sizeof(i))
    time.sleep(0.02)


def yaz(metin):
    for ch in metin:
        gonder(0, ord(ch), 4)
        gonder(0, ord(ch), 4 | 2)


def bekle_kadar(kosul, saniye, hata):
    bitis = time.time() + saniye
    while time.time() < bitis:
        sonuc = kosul()
        if sonuc:
            return sonuc
        time.sleep(0.5)
    raise SystemExit(hata)


def cek():
    hazirla()
    ana, bul, excel = dugmeler()
    if user32.IsIconic(ana):
        user32.ShowWindow(ana, 9)
    user32.SetForegroundWindow(ana)
    time.sleep(1)
    print('Listeleniyor (fareye dokunmayın)...')
    tikla(bul)
    time.sleep(3)
    bekle_kadar(lambda: not user32.IsHungAppWindow(ana), 600, 'Liste 10 dakikada gelmedi.')
    time.sleep(2)
    tikla(excel)
    bekle_kadar(lambda: yazi(user32.GetClassNameW, user32.GetForegroundWindow()) == '#32770', 120,
                'Excel kaydetme penceresi açılmadı.')
    time.sleep(1)
    yol = os.path.join(os.path.expanduser('~'), 'Downloads', 'userlog-%s.xls' % datetime.datetime.now().strftime('%Y%m%d-%H%M%S'))
    yaz(yol)
    gonder(0x0D, 0x1C)
    gonder(0x0D, 0x1C, 2)
    print('Excel yazılıyor...')
    boyut = [-1]

    def yazildi():
        bulunan = glob.glob(yol + '*')                      # LabAsistan adın sonuna bir ".xls" daha ekleyebiliyor
        if not bulunan:
            return None
        simdi = os.path.getsize(bulunan[0])
        onceki, boyut[0] = boyut[0], simdi
        time.sleep(3)
        return bulunan[0] if simdi and simdi == onceki else None

    return bekle_kadar(yazildi, 600, 'Dosya oluşmadı: %s' % yol)


# ---------------------------------------------------------------- analiz

HEMOGRAM = set('WBC RBC HGB HCT MCV MCH MCHC RDW RDW-CV RDW-SD PLT MPV PDW PCT NE% LY% MO% EO% BA% '
               'NEX LYX MOX EOX BAX NE# LY# MO# EO# BA#'.split())
HESAPLANAN = {'ZN': 'ZNBLBB'}     # ZN, ZNBLBB'den hesaplanır: ikisi tek ölçüm

SINIF = {'isaretli': 'İşaretli tekrar', 'aday': 'İşaretsiz tekrar adayı', 'incele': 'İncelenecek',
         'degisti': 'Sonuç değiştirilmiş', 'degil': 'Tekrar değil'}

DEGISIM = re.compile(r'^Test=(.*?) ?,\.EskiSonuç=(.*?) ?,\.YeniSonuç=(.*?) ?,\.(?=Eski|Yeni|Açiklama)', re.S)
GIRIS = re.compile(r'^Test=(.*?) ?,Sonuç=(.*?),\.Eski ornektur', re.S)
NOT = re.compile(r'^Test=(.*?) ?,\.(?:Açiklama|Eski Açiklama)[=:](.*?),\.Eski ornektur', re.S)


def zaman(v):
    if isinstance(v, float):
        return datetime.datetime(1899, 12, 30) + datetime.timedelta(seconds=round(v * 86400))
    return datetime.datetime.strptime(str(v)[:16], '%d.%m.%Y %H:%M')


def sade(deger):
    s = re.sub(r'\s+', '', deger).replace(',', '.')
    try:
        return float(s)
    except ValueError:
        return s.upper()


def oku(yol):
    sayfa = xlsoku.read(yol)[0]
    baslik = [str(h) for h in sayfa[0]]
    k = {h: baslik.index(h) for h in ('Tarih', 'Kullanıcı Adı', 'İşlem', 'Örnek', 'Açıklama')}
    satirlar = []
    for r in sayfa[1:]:
        o = r[k['Örnek']]
        satirlar.append((zaman(r[k['Tarih']]), str(r[k['Kullanıcı Adı']]), str(r[k['İşlem']]),
                         str(int(o)) if isinstance(o, float) else str(o), str(r[k['Açıklama']])))
    satirlar.sort(key=lambda s: s[0])
    return satirlar


def analiz(satirlar):
    olay = collections.defaultdict(list)          # (örnek, test) -> [(zaman, kullanıcı, tür, eski, yeni)]
    notlar, onay, bulgu = {}, collections.defaultdict(list), []

    def ekle(sinif, neden, z, kul, ornek, test, eski='', yeni=''):
        bulgu.append({'sinif': sinif, 'neden': neden, 'z': z, 'kul': kul, 'ornek': ornek,
                      'test': test, 'eski': eski, 'yeni': yeni})

    for z, kul, islem, ornek, acik in satirlar:
        if 'onay' in islem.lower() and 'kaldir' not in islem.lower():
            onay[ornek].append(z)
        if 'tekrar' in islem.lower():
            ekle('isaretli', islem, z, kul, ornek, acik[:80])
        if islem != 'Test sonucu gir':
            continue
        d, g, n = DEGISIM.match(acik), GIRIS.match(acik), NOT.match(acik)
        if d:
            olay[ornek, d[1]].append((z, kul, 'D', d[2].strip(), d[3].strip()))
        elif g:
            olay[ornek, g[1]].append((z, kul, 'G', '', g[2].strip()))
        if 'tekr' in acik.lower():
            test = (d or g or n)
            if test:
                notlar[ornek, test[1]] = (z, kul)

    for (ornek, test), liste in olay.items():
        for i, (z, kul, tur, eski, yeni) in enumerate(liste):
            if tur != 'D':
                continue
            if yeni:
                if sade(eski) == sade(yeni):
                    ekle('degil', 'Yalnız yazım farkı', z, kul, ornek, test, eski, yeni)
                else:
                    ekle('degisti', 'Boşaltılmadan değiştirildi (cihaz mı elle mi belli değil)', z, kul, ornek, test, eski, yeni)
                continue
            sonra = liste[i + 1] if i + 1 < len(liste) else None
            if sonra and sonra[2] == 'G' and sonra[4]:
                if sade(sonra[4]) == sade(eski):
                    ekle('degil', 'Boşaltıldı, aynı değer elle geri girildi', z, kul, ornek, test, eski, sonra[4])
                else:
                    ekle('incele', 'Boşaltıldı, farklı değer elle girildi', z, kul, ornek, test, eski, sonra[4])
            else:
                neden = 'Boşaltıldı, elle giriş yok'
                if not sonra and not any(t > z for t in onay[ornek]):
                    neden += ' (sonrasında onay yok)'
                if eski.startswith('>'):
                    neden += ' - dilüsyon olabilir'
                ekle('aday', neden, z, kul, ornek, test, eski, sonra[3] if sonra else '')

    var = {(b['ornek'], b['test']) for b in bulgu if b['sinif'] == 'aday'}
    for (ornek, test), (z, kul) in notlar.items():
        if (ornek, test) not in var:
            ekle('aday', 'Sonuç notunda "tekrar" yazıyor', z, kul, ornek, test)

    anahtar = {(b['ornek'], b['test'], b['sinif']) for b in bulgu}
    bulgu = [b for b in bulgu if not (b['test'] in HESAPLANAN and (b['ornek'], HESAPLANAN[b['test']], b['sinif']) in anahtar)]

    # "çalışma": hemogram parametreleri birlikte tek tüp çalışmasıdır (2 dakika içindekiler)
    bulgu.sort(key=lambda b: (b['ornek'], b['z']))
    son, no = {}, 0
    for b in bulgu:
        if b['sinif'] not in ('aday', 'isaretli'):
            b['calisma'] = ''
            continue
        ad = 'HEMOGRAM' if b['test'].upper() in HEMOGRAM else b['test']
        k = (b['ornek'], ad)
        if ad != 'HEMOGRAM' or k not in son or (b['z'] - son[k][1]).total_seconds() > 120:
            no += 1
            son[k] = (no, b['z'])
        else:
            son[k] = (son[k][0], b['z'])
        b['calisma'], b['panel'] = son[k][0], ad
    return bulgu


# ---------------------------------------------------------------- rapor

def xlsx(yol, sayfalar):
    def kolon(n):                      # 0 -> A, 26 -> AA
        return (kolon(n // 26 - 1) if n >= 26 else '') + chr(65 + n % 26)

    def hucre(v, ref):
        if isinstance(v, (int, float)):
            return '<c r="%s"><v>%s</v></c>' % (ref, v)
        return '<c r="%s" t="inlineStr"><is><t xml:space="preserve">%s</t></is></c>' % (ref, escape(re.sub(r'[\x00-\x08\x0b-\x1f]', '', str(v))))

    ns = 'http://schemas.openxmlformats.org/'
    with zipfile.ZipFile(yol, 'w', zipfile.ZIP_DEFLATED) as z:
        z.writestr('[Content_Types].xml', '<Types xmlns="%spackage/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>%s</Types>' % (
            ns, ''.join('<Override PartName="/xl/worksheets/s%d.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' % i for i in range(len(sayfalar)))))
        z.writestr('_rels/.rels', '<Relationships xmlns="%spackage/2006/relationships"><Relationship Id="r1" Type="%sofficeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' % (ns, ns))
        z.writestr('xl/workbook.xml', '<workbook xmlns="%sspreadsheetml/2006/main" xmlns:r="%sofficeDocument/2006/relationships"><sheets>%s</sheets></workbook>' % (
            ns, ns, ''.join('<sheet name="%s" sheetId="%d" r:id="r%d"/>' % (escape(a), i + 1, i) for i, (a, _, _) in enumerate(sayfalar))))
        z.writestr('xl/_rels/workbook.xml.rels', '<Relationships xmlns="%spackage/2006/relationships">%s</Relationships>' % (
            ns, ''.join('<Relationship Id="r%d" Type="%sofficeDocument/2006/relationships/worksheet" Target="worksheets/s%d.xml"/>' % (i, ns, i) for i in range(len(sayfalar)))))
        for i, (_, genislik, satirlar) in enumerate(sayfalar):
            z.writestr('xl/worksheets/s%d.xml' % i, '<worksheet xmlns="%sspreadsheetml/2006/main"><cols>%s</cols><sheetData>%s</sheetData></worksheet>' % (
                ns, ''.join('<col min="%d" max="%d" width="%d" customWidth="1"/>' % (n + 1, n + 1, g) for n, g in enumerate(genislik)),
                ''.join('<row r="%d">%s</row>' % (y, ''.join(hucre(v, kolon(x) + str(y)) for x, v in enumerate(s))) for y, s in enumerate(satirlar, 1))))


def rapor(dosya):
    try:
        satirlar = oku(dosya)
    except ValueError:
        raise SystemExit('Bu dosya User Log değil (LabAsistan\'da "User Log" sekmesi seçili olmalı).')
    if not satirlar:
        raise SystemExit('Listede satır yok: LabAsistan\'daki tarih aralığını kontrol edin.')
    if len({x[3] for x in satirlar}) < 3:
        print('UYARI: dosyada yalnız birkaç numune var. "Örnek No" kutusu boş mu?')
    bulgu = analiz(satirlar)
    say = collections.Counter(b['sinif'] for b in bulgu)
    calisma = {b['calisma']: b for b in bulgu if b['calisma']}

    ozet = [['Dosya', os.path.basename(dosya)],
            ['Kapsam', '%s - %s' % (satirlar[0][0].strftime('%d.%m.%Y %H:%M'), satirlar[-1][0].strftime('%d.%m.%Y %H:%M'))],
            ['Log satırı', len(satirlar)], [], ['Sınıf', 'Satır']]
    ozet += [[SINIF[k], say[k]] for k in SINIF]
    ozet += [[], ['Tekrar çalışma adayı (hemogram tek sayılır)', len(calisma)], [], ['Test / panel', 'Tekrar çalışma adayı']]
    ozet += [list(x) for x in collections.Counter(b['panel'] for b in calisma.values()).most_common()]
    ozet += [[], ['Kullanıcı', 'Tekrar çalışma adayı']]
    ozet += [list(x) for x in collections.Counter(b['kul'] for b in calisma.values()).most_common()]

    baslik = ['Tarih', 'Saat', 'Örnek', 'Test', 'Silinen / eski', 'Sonraki / yeni', 'Kullanıcı', 'Neden', 'Sınıf', 'Çalışma no', 'Uzman kararı']

    def liste(*siniflar):
        return [baslik] + [[b['z'].strftime('%d.%m.%Y'), b['z'].strftime('%H:%M:%S'), b['ornek'], b['test'], b['eski'],
                            b['yeni'], b['kul'], b['neden'], b['sinif'].upper(), b['calisma'], ''] for b in bulgu if b['sinif'] in siniflar]

    gen = [11, 9, 12, 16, 14, 14, 14, 52, 10, 11, 16]
    yol = os.path.join(os.path.dirname(os.path.abspath(dosya)),
                       'tekrar-raporu-%s-%s.xlsx' % (satirlar[0][0].strftime('%Y%m%d'), datetime.datetime.now().strftime('%H%M%S')))
    xlsx(yol, [('Özet', [44, 22], ozet),
               ('Tekrar adayları', gen, liste('isaretli', 'aday', 'incele')),
               ('Değiştirilen', gen, liste('degisti')),
               ('Tekrar değil', gen, liste('degil'))])
    for k in SINIF:
        print('  %-26s %5d' % (SINIF[k], say[k]))
    print('  %-26s %5d' % ('Tekrar çalışma adayı', len(calisma)))
    print('Rapor:', yol)


def main(a):
    komut = a[0] if a else 'cek'
    if komut == 'cek':
        rapor(cek())
    elif komut == 'analiz':
        if len(a) > 1:
            dosya = a[1]
        else:
            bulunan = glob.glob(os.path.join(os.path.expanduser('~'), 'Downloads', 'userlog*.xls*'))
            if not bulunan:
                raise SystemExit('İndirilenler klasöründe userlog*.xls yok.')
            dosya = max(bulunan, key=os.path.getmtime)
        rapor(dosya)
    else:
        print(__doc__)


if __name__ == '__main__':
    main(sys.argv[1:])
