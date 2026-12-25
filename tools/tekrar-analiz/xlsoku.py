"""BIFF8 .xls okuyucu (yalnızca standart kütüphane)."""
import struct, datetime

def stream(path):
    d = open(path, 'rb').read()
    ss = 1 << struct.unpack_from('<H', d, 30)[0]
    nfat, dirstart = struct.unpack_from('<I', d, 44)[0], struct.unpack_from('<I', d, 48)[0]
    cutoff, mfstart = struct.unpack_from('<I', d, 56)[0], struct.unpack_from('<I', d, 60)[0]
    difat_start, ndifat = struct.unpack_from('<II', d, 68)
    sec = lambda n: d[(n + 1) * ss:(n + 2) * ss]
    difat = list(struct.unpack_from('<109I', d, 76))
    for _ in range(ndifat):
        v = struct.unpack('<%dI' % (ss // 4), sec(difat_start))
        difat += v[:-1]; difat_start = v[-1]
    fat = []
    for s in difat[:nfat]:
        fat += struct.unpack('<%dI' % (ss // 4), sec(s))
    def chain(s):
        out = []
        while s < 0xFFFFFFFA:
            out.append(sec(s)); s = fat[s]
        return b''.join(out)
    dr = chain(dirstart)
    ents = {}
    for i in range(0, len(dr), 128):
        e = dr[i:i + 128]
        n = e[:max(struct.unpack_from('<H', e, 64)[0] - 2, 0)].decode('utf-16le', 'ignore')
        ents[n] = struct.unpack_from('<II', e, 116)
    start, size = ents.get('Workbook') or ents['Book']
    if size >= cutoff:
        return chain(start)[:size]
    mini = chain(ents['Root Entry'][0]); mf = chain(mfstart)
    mfat = struct.unpack('<%dI' % (len(mf) // 4), mf)
    out = []
    while start < 0xFFFFFFFA:
        out.append(mini[start * 64:start * 64 + 64]); start = mfat[start]
    return b''.join(out)[:size]

def records(b):
    p = 0
    while p + 4 <= len(b):
        t, n = struct.unpack_from('<HH', b, p)
        yield t, b[p + 4:p + 4 + n]
        p += 4 + n

def sst(chunks):
    ci, p = 0, 8
    def need():
        nonlocal ci, p
        if p >= len(chunks[ci]):
            ci += 1; p = 0
    def take(n):
        nonlocal p
        out = b''
        while n:
            need()
            x = chunks[ci][p:p + n]; out += x; p += len(x); n -= len(x)
        return out
    total = struct.unpack_from('<I', chunks[0], 4)[0]
    res = []
    for _ in range(total):
        cch = struct.unpack('<H', take(2))[0]; fl = take(1)[0]
        runs = struct.unpack('<H', take(2))[0] if fl & 8 else 0
        ext = struct.unpack('<I', take(4))[0] if fl & 4 else 0
        wide = fl & 1; s = ''
        while cch:
            if p >= len(chunks[ci]):
                ci += 1; wide = chunks[ci][0] & 1; p = 1
            w = 2 if wide else 1
            k = min(cch, (len(chunks[ci]) - p) // w)
            s += chunks[ci][p:p + k * w].decode('utf-16le' if wide else 'latin-1')
            p += k * w; cch -= k
        take(runs * 4 + ext)
        res.append(s)
    return res

def rk(v):
    x = float(v >> 2) if v & 2 else struct.unpack('<d', struct.pack('<Q', (v & 0xFFFFFFFC) << 32))[0]
    if v & 2 and v & 0x80000000:
        x -= 1 << 30
    return x / 100 if v & 1 else x

def read(path):
    raw = open(path, 'rb').read(8)
    if raw[:4] != b'\xd0\xcf\x11\xe0':
        raise SystemExit('OLE değil: %r' % raw)
    recs = list(records(stream(path)))
    strings = []
    for i, (t, x) in enumerate(recs):
        if t == 0x00FC:
            ch = [x]; j = i + 1
            while recs[j][0] == 0x003C:
                ch.append(recs[j][1]); j += 1
            strings = sst(ch)
    sheets, cells = [], None
    for t, x in recs:
        if t == 0x0809 and struct.unpack_from('<H', x, 2)[0] == 0x10:
            cells = {}; sheets.append(cells)
        if cells is None:
            continue
        if t in (0x00FD, 0x0203, 0x027E, 0x0204, 0x0006):
            r, c = struct.unpack_from('<HH', x, 0)
            if t == 0x00FD: cells[r, c] = strings[struct.unpack_from('<I', x, 6)[0]]
            elif t == 0x0203: cells[r, c] = struct.unpack_from('<d', x, 6)[0]
            elif t == 0x027E: cells[r, c] = rk(struct.unpack_from('<I', x, 6)[0])
            elif t == 0x0204:
                n = struct.unpack_from('<H', x, 6)[0]
                cells[r, c] = x[9:9 + n * 2].decode('utf-16le') if x[8] & 1 else x[9:9 + n].decode('cp1254')
        elif t == 0x00BD:
            r, c = struct.unpack_from('<HH', x, 0)
            for k in range((len(x) - 6) // 6):
                cells[r, c + k] = rk(struct.unpack_from('<I', x, 4 + k * 6 + 2)[0])
    out = []
    for cells in sheets:
        if not cells:
            out.append([]); continue
        nr = max(r for r, c in cells) + 1; nc = max(c for r, c in cells) + 1
        out.append([[cells.get((r, c), '') for c in range(nc)] for r in range(nr)])
    return out
