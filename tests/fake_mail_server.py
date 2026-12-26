#!/usr/bin/env python3
"""Fake IMAP + SMTP server for Catchalias tests (plaintext, in memory).

IMAP: Dovecot-like with namespace prefix "INBOX." and delimiter ".".
SMTP: captures messages as JSON lines; recipients containing "reject" get 550,
"tempfail" get 451.
"""
import asyncio, json, re, sys, base64, time

IMAP_PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 14300
SMTP_PORT = int(sys.argv[2]) if len(sys.argv) > 2 else 12500
CAPTURE = sys.argv[3] if len(sys.argv) > 3 else '/tmp/catchalias_smtp.jsonl'
USER, PASS = 'catchall@a.example.at', 'p"ss\\wörd'

folders = {'INBOX': {'uidvalidity': 4242, 'next': 1, 'msgs': []}}

def folder(name):
    return folders.get(name)

class Imap:
    def __init__(self, r, w):
        self.r, self.w, self.sel = r, w, None

    async def send(self, data):
        self.w.write(data if isinstance(data, bytes) else data.encode())
        await self.w.drain()

    async def readline(self):
        line = await self.r.readline()
        if not line:
            raise ConnectionError
        return line

    async def read_command(self):
        """Read a full command, resolving synchronising literals."""
        parts = []
        while True:
            line = await self.readline()
            m = re.search(rb'\{(\d+)\}\r\n$', line)
            if m:
                parts.append(line[:m.start()])
                await self.send('+ go ahead\r\n')
                n = int(m.group(1))
                data = await self.r.readexactly(n)
                parts.append(b'"\x00LIT%d\x00"' % len(LITS))
                LITS.append(data)
                continue
            parts.append(line.rstrip(b'\r\n'))
            return b''.join(parts)

    async def run(self):
        await self.send('* OK [CAPABILITY IMAP4rev1] Fake ready\r\n')
        authed = False
        while True:
            try:
                raw = await self.read_command()
            except (ConnectionError, asyncio.IncompleteReadError):
                return
            text = raw.decode('utf-8', 'replace')
            tag, _, rest = text.partition(' ')
            cmd, _, args = rest.partition(' ')
            cmd = cmd.upper()
            uid = False
            if cmd == 'UID':
                uid = True
                cmd, _, args = args.partition(' ')
                cmd = cmd.upper()
            try:
                if cmd == 'CAPABILITY':
                    await self.send('* CAPABILITY IMAP4rev1 MOVE UIDPLUS NAMESPACE LITERAL+\r\n')
                elif cmd == 'LOGIN':
                    u, p = [unq(x) for x in tokens(args)]
                    if u != USER or p != PASS:
                        await self.send(f'{tag} NO [AUTHENTICATIONFAILED] bad\r\n'); continue
                    authed = True
                elif cmd == 'LOGOUT':
                    await self.send('* BYE bye\r\n'); await self.send(f'{tag} OK done\r\n'); self.w.close(); return
                elif not authed:
                    await self.send(f'{tag} NO login first\r\n'); continue
                elif cmd == 'NAMESPACE':
                    await self.send('* NAMESPACE (("INBOX." ".")) NIL NIL\r\n')
                elif cmd == 'LIST':
                    for name in sorted(folders):
                        await self.send(f'* LIST (\\HasNoChildren) "." "{name}"\r\n')
                elif cmd == 'CREATE':
                    name = unq(tokens(args)[0])
                    if name in folders:
                        await self.send(f'{tag} NO [ALREADYEXISTS] exists\r\n'); continue
                    folders[name] = {'uidvalidity': int(time.time()) % 100000, 'next': 1, 'msgs': []}
                elif cmd == 'SUBSCRIBE':
                    pass
                elif cmd == 'SELECT':
                    name = unq(tokens(args)[0])
                    f = folder(name)
                    if not f:
                        await self.send(f'{tag} NO no such folder\r\n'); continue
                    self.sel = name
                    await self.send(f'* {len(f["msgs"])} EXISTS\r\n* OK [UIDVALIDITY {f["uidvalidity"]}] ok\r\n')
                elif cmd == 'STATUS':
                    name = unq(tokens(args)[0])
                    f = folder(name)
                    unseen = sum(1 for m in f['msgs'] if '\\Seen' not in m['flags'])
                    await self.send(f'* STATUS "{name}" (MESSAGES {len(f["msgs"])} UNSEEN {unseen})\r\n')
                elif cmd == 'APPEND':
                    toks = tokens(args)
                    name = unq(toks[0])
                    data = LITS[int(re.search(r'LIT(\d+)', toks[-1]).group(1))]
                    f = folder(name)
                    f['msgs'].append({'uid': f['next'], 'flags': ['\\Seen'], 'data': data, 'date': time.time()})
                    f['next'] += 1
                elif cmd == 'SEARCH':
                    f = folder(self.sel)
                    res = []
                    for m in f['msgs']:
                        if 'BEFORE' in args.upper():
                            ds = args.split()[-1]
                            if m['date'] >= time.mktime(time.strptime(ds, '%d-%b-%Y')):
                                continue
                        if '\\Deleted' in m['flags']:
                            continue
                        res.append(str(m['uid']))
                    await self.send('* SEARCH ' + ' '.join(res) + '\r\n')
                elif cmd == 'FETCH':
                    uset, _, items = args.partition(' ')
                    f = folder(self.sel)
                    wanted = set(int(x) for x in uset.split(','))
                    for seq, m in enumerate(f['msgs'], 1):
                        if m['uid'] not in wanted:
                            continue
                        flags = ' '.join(m['flags'])
                        if 'HEADER.FIELDS' in items:
                            hdr = m['data'].split(b'\r\n\r\n', 1)[0] + b'\r\n\r\n'
                            names = re.search(r'\(([^()]*)\)\]', items).group(1).split()
                            keep = []
                            for line in re.split(rb'\r\n(?![ \t])', hdr):
                                n = line.split(b':', 1)[0].decode(errors='replace').upper()
                                if n in names:
                                    keep.append(line)
                            body = b'\r\n'.join(keep) + b'\r\n\r\n'
                            key = 'BODY[HEADER.FIELDS (' + ' '.join(names) + ')]'
                            await self.send(f'* {seq} FETCH (UID {m["uid"]} RFC822.SIZE {len(m["data"])} INTERNALDATE "{time.strftime("%d-%b-%Y %H:%M:%S +0000", time.gmtime(m["date"]))}" FLAGS ({flags}) {key} {{{len(body)}}}\r\n'.encode() + body + b')\r\n')
                        else:
                            await self.send(f'* {seq} FETCH (UID {m["uid"]} RFC822.SIZE {len(m["data"])} FLAGS ({flags}) BODY[] {{{len(m["data"])}}}\r\n'.encode() + m['data'] + b')\r\n')
                elif cmd in ('MOVE', 'COPY'):
                    u, dest = tokens(args)
                    dest = unq(dest)
                    f, d = folder(self.sel), folder(dest)
                    if d is None:
                        await self.send(f'{tag} NO [TRYCREATE] no folder\r\n'); continue
                    for m in list(f['msgs']):
                        if m['uid'] == int(u):
                            d['msgs'].append({'uid': d['next'], 'flags': list(m['flags']), 'data': m['data'], 'date': m['date']})
                            d['next'] += 1
                            if cmd == 'MOVE':
                                f['msgs'].remove(m)
                elif cmd == 'STORE':
                    uset = args.split(' ')[0]
                    f = folder(self.sel)
                    for m in f['msgs']:
                        if str(m['uid']) in uset.split(','):
                            m['flags'].append('\\Deleted')
                elif cmd == 'EXPUNGE':
                    f = folder(self.sel)
                    f['msgs'] = [m for m in f['msgs'] if '\\Deleted' not in m['flags']]
                else:
                    await self.send(f'{tag} BAD unknown {cmd}\r\n'); continue
                await self.send(f'{tag} OK {cmd} completed\r\n')
            except Exception as e:  # noqa
                await self.send(f'{tag} BAD error {e!r}\r\n')

LITS = []

def tokens(s):
    out, i = [], 0
    while i < len(s):
        if s[i] == ' ':
            i += 1; continue
        if s[i] == '"':
            j = i + 1; buf = '"'
            while j < len(s) and s[j] != '"':
                if s[j] == '\\':
                    buf += s[j]; j += 1
                buf += s[j]; j += 1
            out.append(buf + '"'); i = j + 1
        elif s[i] == '(':
            j = s.index(')', i); out.append(s[i:j + 1]); i = j + 1
        else:
            j = i
            while j < len(s) and s[j] != ' ':
                j += 1
            out.append(s[i:j]); i = j
    return out

def unq(t):
    m = re.fullmatch(r'"\x00LIT(\d+)\x00"', t)
    if m:
        return LITS[int(m.group(1))].decode('utf-8')
    if t.startswith('"'):
        return re.sub(r'\\(.)', r'\1', t[1:-1])
    return t

async def smtp(r, w):
    async def send(s):
        w.write(s.encode()); await w.drain()
    await send('220 fake.smtp ESMTP\r\n')
    mail_from, rcpts = None, []
    while True:
        line = await r.readline()
        if not line:
            return
        l = line.decode('utf-8', 'replace').rstrip('\r\n')
        u = l.upper()
        if u.startswith('EHLO'):
            await send('250-fake.smtp\r\n250-AUTH PLAIN LOGIN\r\n250-8BITMIME\r\n250 SIZE 52428800\r\n')
        elif u.startswith('AUTH PLAIN'):
            dec = base64.b64decode(l.split(' ', 2)[2]).split(b'\x00')
            ok = dec[1].decode() == USER and dec[2].decode() == PASS
            await send('235 ok\r\n' if ok else '535 bad auth\r\n')
        elif u.startswith('MAIL FROM:'):
            mail_from = re.search(r'<([^>]*)>', l).group(1); rcpts = []
            await send('250 ok\r\n')
        elif u.startswith('RCPT TO:'):
            a = re.search(r'<([^>]*)>', l).group(1)
            if 'reject' in a:
                await send('550 5.1.1 no such user\r\n')
            elif 'tempfail' in a:
                await send('451 4.3.0 try later\r\n')
            else:
                rcpts.append(a); await send('250 ok\r\n')
        elif u == 'DATA':
            await send('354 go\r\n')
            buf = b''
            while True:
                dl = await r.readline()
                if dl == b'.\r\n':
                    break
                if dl.startswith(b'..'):
                    dl = dl[1:]
                buf += dl
            with open(CAPTURE, 'a') as fh:
                fh.write(json.dumps({'from': mail_from, 'to': rcpts, 'data': buf.decode('utf-8', 'replace')}) + '\n')
            await send('250 queued\r\n')
        elif u == 'RSET':
            await send('250 ok\r\n')
        elif u == 'QUIT':
            await send('221 bye\r\n'); w.close(); return
        else:
            await send('502 unknown\r\n')

async def main():
    s1 = await asyncio.start_server(lambda r, w: Imap(r, w).run(), '127.0.0.1', IMAP_PORT)
    s2 = await asyncio.start_server(smtp, '127.0.0.1', SMTP_PORT)
    print('ready', flush=True)
    async with s1, s2:
        await asyncio.gather(s1.serve_forever(), s2.serve_forever())

asyncio.run(main())
