import email
import email.policy
import hashlib
import json
import os
import re
import socketserver
import sys
import threading
import time
from html.parser import HTMLParser
from urllib.parse import urlparse

os.umask(0o077)
output, ready = sys.argv[1:3]
lock = threading.Lock()
recipient = 'n04-smtp-smoke@example.test'
sender = 'n04-sender@example.test'


class Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.urls = []

    def handle_starttag(self, tag, attrs):
        if tag == 'a':
            self.urls.extend(value for key, value in attrs if key == 'href' and value)


def summarize(data):
    message = email.message_from_bytes(data, policy=email.policy.default)
    html = '\n'.join(part.get_content() for part in message.walk() if part.get_content_type() == 'text/html')
    plain = '\n'.join(part.get_content() for part in message.walk() if part.get_content_type() == 'text/plain')
    parser = Links()
    parser.feed(html)
    allowed = []
    for link in parser.urls:
        parsed = urlparse(link)
        if parsed.scheme == 'http' and parsed.netloc == '127.0.0.1:19845' and re.fullmatch(r'/office/orders/\d+', parsed.path) and parsed.query == 'staff_notification=1' and not parsed.fragment:
            allowed.append(link)
    target = allowed[0] if allowed else None
    subject_match = re.fullmatch(r'Поступил новый заказ №(ORD\d+)', str(message['Subject']))
    payload = (str(message['Subject']) + '\n' + html + '\n' + plain).lower()
    return {
        'accepted': True,
        'recipient_ok': [address.addr_spec.lower() for address in message['To'].addresses] == [recipient],
        'subject_order': subject_match.group(1) if subject_match else None,
        'target': target,
        'text_link': bool(target and target in plain),
        'button': 'Открыть заказ' in html,
        'shop_present': 'светофор мебели' in payload,
        'date_present': bool(re.search(r'\b\d{2}\.\d{2}\.\d{4}\s+\d{2}:\d{2}\b', html + '\n' + plain)),
        'message_id_fingerprint': hashlib.sha256(str(message['Message-ID']).encode('utf-8')).hexdigest(),
        'message_id_present': bool(re.fullmatch(r'<staff-[a-f0-9]{64}@staff-notifications\.invalid>', str(message['Message-ID']))),
        'no_buyer_data': not any(value in payload for value in ('n04buyersecret', 'n04-private-buyer@example.test', '79991234567', 'n04commentsecret')),
    }


class SMTP(socketserver.StreamRequestHandler):
    def reply(self, line):
        self.wfile.write(line + b'\r\n')
        self.wfile.flush()

    def handle(self):
        self.connection.settimeout(12)
        self.reply(b'220 n04.loopback ESMTP')
        sender_ok = recipient_ok = False
        while line := self.rfile.readline(65537):
            if len(line) > 65536:
                self.reply(b'500 line too long')
                return
            command = line.strip().lower()
            if command.startswith((b'ehlo ', b'helo ')):
                self.reply(b'250 n04.loopback')
            elif command.startswith(b'mail from:'):
                sender_ok = bool(re.fullmatch(rb'mail from:\s*<' + re.escape(sender.encode()) + rb'>(?: .*)?', command))
                recipient_ok = False
                self.reply(b'250 OK' if sender_ok else b'550 synthetic sender required')
            elif command.startswith(b'rcpt to:'):
                recipient_ok = sender_ok and bool(re.fullmatch(rb'rcpt to:\s*<' + re.escape(recipient.encode()) + rb'>(?: .*)?', command))
                self.reply(b'250 OK' if recipient_ok else b'550 synthetic recipient required')
            elif command == b'data' and sender_ok and recipient_ok:
                self.reply(b'354 End data with <CRLF>.<CRLF>')
                body = bytearray()
                while line := self.rfile.readline(65537):
                    if line in (b'.\r\n', b'.\n'):
                        break
                    body.extend(line[1:] if line.startswith(b'..') else line)
                    if len(body) > 1024 * 1024 or len(line) > 65536:
                        self.reply(b'552 message too large')
                        return
                else:
                    return
                try:
                    row = summarize(bytes(body))
                except Exception:
                    self.reply(b'554 invalid test message')
                    return
                mode_file = os.environ.get('STAFF_N06_SMTP_MODE')
                mode = 'accept'
                if mode_file and os.path.isfile(mode_file):
                    with open(mode_file, encoding='utf-8') as selected:
                        mode = selected.read().strip()
                if mode == 'reject451':
                    row['accepted'] = False
                    row['smtp_status'] = 451
                elif mode == 'drop':
                    row['smtp_status'] = None
                else:
                    row['smtp_status'] = 250
                with lock, open(output, 'a', encoding='utf-8') as capture:
                    capture.write(json.dumps(row, ensure_ascii=False) + '\n')
                if mode == 'reject451':
                    self.reply(b'451 temporary test rejection')
                    sender_ok = recipient_ok = False
                    continue
                if mode == 'drop':
                    return
                # Окно для двух воркеров MySQL; реальный 250 после DATA.
                barrier = os.environ.get('STAFF_SUBSCRIPTION_SMTP_BARRIER')
                if barrier and os.path.exists(barrier + '.armed'):
                    # N05-R01: only loopback CI. Hold final ACK after DATA to
                    # exercise the already-started SMTP boundary, not a DB lock.
                    with open(barrier + '.ready', 'w', encoding='utf-8'):
                        pass
                    deadline = time.monotonic() + 4
                    while not os.path.exists(barrier + '.release'):
                        if time.monotonic() >= deadline:
                            return
                        time.sleep(0.01)
                    if os.path.exists(barrier + '.drop'):
                        return
                else:
                    time.sleep(0.3)
                self.reply(b'250 accepted')
                sender_ok = recipient_ok = False
            elif command == b'rset':
                sender_ok = recipient_ok = False
                self.reply(b'250 OK')
            elif command == b'noop':
                self.reply(b'250 OK')
            elif command == b'quit':
                self.reply(b'221 Bye')
                return
            else:
                self.reply(b'500 Unsupported command')


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True

    def handle_error(self, request, client_address):
        # Не раскрывать содержимое писем или сетевые аргументы в CI.
        pass


with Server(('127.0.0.1', 19846), SMTP) as server:
    with open(output, 'w', encoding='utf-8'):
        pass
    with open(ready, 'w', encoding='utf-8') as marker:
        marker.write('ready\n')
    server.serve_forever()
