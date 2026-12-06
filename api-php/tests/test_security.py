"""Real HTTP + isolated MariaDB tests; never connects to the project's database."""
import http.cookiejar
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[2]


class Client:
    def __init__(self, base):
        self.base = base
        self.cookies = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cookies))
        self.csrf = None

    def request(self, method, path, body=None, headers=None, csrf=True):
        request_headers = dict(headers or {})
        if body is not None:
            request_headers['Content-Type'] = 'application/json'
        if csrf and self.csrf and method in ['POST', 'PUT', 'PATCH', 'DELETE']:
            request_headers['X-CSRF-Token'] = self.csrf
        raw = json.dumps(body).encode() if body is not None else None
        request = urllib.request.Request(self.base + path, data=raw, method=method, headers=request_headers)
        try:
            response = self.opener.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            text = response.read().decode()
            data = json.loads(text) if 'application/json' in response.headers.get('Content-Type', '') else text
            return response.status, data, response.headers

    def token(self):
        status, data, _ = self.request('GET', '/csrf')
        if status != 200:
            raise AssertionError('CSRF endpoint failed')
        self.csrf = data['csrfToken']
        return self.csrf


class SecurityTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        for binary in ['php', 'mariadbd', 'mariadb-install-db', 'mariadb']:
            if not shutil.which(binary):
                raise RuntimeError(f'Required test runtime missing: {binary}')
        cls.temp = tempfile.TemporaryDirectory(prefix='sbor-security-')
        cls.addClassCleanup(cls.temp.cleanup)
        cls.folder = Path(cls.temp.name)
        cls.socket = str(cls.folder / 'mysql.sock')
        cls.log = open(cls.folder / 'runtime.log', 'w+')
        cls.addClassCleanup(cls.log.close)
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(cls.folder / 'db'),
                        '--auth-root-authentication-method=normal', '--skip-test-db'],
                       stdout=cls.log, stderr=cls.log, check=True)
        cls.db = subprocess.Popen(['mariadbd', '--no-defaults', '--user=' + __import__('pwd').getpwuid(os.getuid()).pw_name,
                                   '--datadir=' + str(cls.folder / 'db'), '--socket=' + cls.socket,
                                   '--pid-file=' + str(cls.folder / 'mysql.pid'), '--skip-networking'],
                                  stdout=cls.log, stderr=cls.log)
        cls.addClassCleanup(cls.stop, cls.db)
        for _ in range(100):
            ready = subprocess.run(['mariadb', '--no-defaults', '--socket=' + cls.socket, '-u', 'root', '-e', 'SELECT 1'],
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            if ready.returncode == 0:
                break
            time.sleep(0.1)
        else:
            raise RuntimeError('Temporary MariaDB did not start')
        cls.sql((ROOT / 'database/sbor_mysql.sql').read_text())
        env = dict(os.environ, DB_DSN=f'mysql:unix_socket={cls.socket};dbname=sbor;charset=utf8mb4',
                   DB_USER='root', DB_PASSWORD='', ADMIN_EMAILS='admin-test@example.test,admin-login@example.test',
                   FRONTEND_ORIGIN='http://localhost:8080', SYNC_AUTO='0')
        cls.base = cls.start_api(env)

    @classmethod
    def stop(cls, process):
        process.terminate()
        try:
            process.wait(timeout=10)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()

    @classmethod
    def sql(cls, query):
        return subprocess.run(['mariadb', '--no-defaults', '--socket=' + cls.socket, '-u', 'root', '-N', '-B'],
                              input=query, text=True, capture_output=True, check=True).stdout.strip()

    @classmethod
    def start_api(cls, env):
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        process = subprocess.Popen(['php', '-d', 'display_errors=0', '-d', 'log_errors=1',
                                    '-d', 'error_log=' + str(cls.folder / 'php-errors.log'),
                                    '-d', 'session.save_path=' + str(cls.folder),
                                    '-S', f'127.0.0.1:{port}', '-t', str(ROOT / 'api-php/public'),
                                    str(ROOT / 'api-php/public/index.php')],
                                   env=env, stdout=cls.log, stderr=cls.log)
        cls.addClassCleanup(cls.stop, process)
        base = f'http://127.0.0.1:{port}'
        for _ in range(100):
            try:
                if Client(base).request('GET', '/api/health')[0] == 200:
                    return base
            except (OSError, urllib.error.URLError):
                pass
            time.sleep(0.05)
        raise RuntimeError('Temporary PHP server did not start')

    def signup(self, email=None, password=' Test-pass-42 '):
        client = Client(self.base)
        client.token()
        email = email or f'{uuid.uuid4().hex}@example.test'
        status, data, _ = client.request('POST', '/api/auth/register',
                                        {'email': email, 'password': password, 'full_name': 'Test Person'})
        self.assertEqual(status, 201)
        client.token()
        return client, data['user'], email

    def event(self, **changes):
        data = {'title': 'Test event', 'description': 'Description of a test event', 'category': 'Конференция',
                'starts_at': '2026-12-20T10:00', 'venue_name': 'Test hall', 'address': 'Test street 10',
                'capacity': 2, 'price': 0, 'is_published': True}
        data.update(changes)
        return data

    def test_accounts_migration_preserves_existing_data(self):
        before = self.sql('USE sbor; SELECT COUNT(*) FROM profiles; SELECT COUNT(*) FROM events;')
        for _ in range(2):
            self.sql((ROOT / 'database/migrations/001_accounts.sql').read_text())
        self.assertEqual(self.sql('USE sbor; SELECT COUNT(*) FROM profiles; SELECT COUNT(*) FROM events;'), before)

    def test_registration_stores_hash_and_login_preserves_spaces(self):
        client, user, email = self.signup()
        stored = self.sql(f"USE sbor; SELECT password_hash FROM accounts WHERE id='{user['id']}';")
        self.assertNotEqual(stored, ' Test-pass-42 ')
        self.assertTrue(stored.startswith('$'))
        client.request('POST', '/api/auth/logout')
        self.assertEqual(client.request('GET', '/api/auth/me')[0], 401)
        client.token()
        self.assertEqual(client.request('POST', '/api/auth/login', {'email': email, 'password': 'Test-pass-42'})[0], 401)
        self.assertEqual(client.request('POST', '/api/auth/login', {'email': email.upper(), 'password': ' Test-pass-42 '})[0], 200)
        self.assertEqual(client.request('GET', '/api/auth/me')[1]['user']['id'], user['id'])

    def test_email_uniqueness(self):
        client, _, email = self.signup()
        status, data, _ = client.request('POST', '/api/auth/register',
                                        {'email': email.upper(), 'password': 'Test-pass-42', 'full_name': 'Test Person'})
        self.assertEqual(status, 422)
        self.assertEqual(data['fields']['email'], 'taken')

    def test_foreign_key_prevents_orphan_account(self):
        with self.assertRaises(subprocess.CalledProcessError):
            self.sql("USE sbor; INSERT INTO accounts(id,email,password_hash) VALUES(UUID(),'orphan@example.test','not-a-real-hash');")

    def test_json_security_headers_and_exact_cors(self):
        client = Client(self.base)
        _, _, headers = client.request('GET', '/csrf', headers={'Origin': 'http://localhost:8080'})
        self.assertEqual(headers['X-Content-Type-Options'], 'nosniff')
        self.assertEqual(headers['X-Frame-Options'], 'DENY')
        self.assertEqual(headers['Access-Control-Allow-Origin'], 'http://localhost:8080')
        self.assertEqual(headers['Access-Control-Allow-Credentials'], 'true')
        self.assertIn('HttpOnly', headers['Set-Cookie'])
        self.assertIn('SameSite=Lax', headers['Set-Cookie'])
        _, _, headers = client.request('GET', '/csrf', headers={'Origin': 'http://localhost:8080.evil.test'})
        self.assertIsNone(headers.get('Access-Control-Allow-Origin'))

    def test_csrf_required_on_all_mutating_methods(self):
        client = Client(self.base)
        for method in ['POST', 'PUT', 'PATCH', 'DELETE']:
            with self.subTest(method=method):
                self.assertEqual(client.request(method, '/api/events', {}, csrf=False)[0], 403)

    def test_login_rotates_session_and_csrf(self):
        client = Client(self.base)
        old = client.token()
        session = next(cookie.value for cookie in client.cookies if cookie.name == 'PHPSESSID')
        email = f'{uuid.uuid4().hex}@example.test'
        self.assertEqual(client.request('POST', '/api/auth/register',
                         {'email': email, 'password': 'Test-pass-42', 'full_name': 'Test Person'})[0], 201)
        self.assertNotEqual(next(cookie.value for cookie in client.cookies if cookie.name == 'PHPSESSID'), session)
        self.assertEqual(client.request('POST', '/api/auth/logout')[0], 403)
        self.assertNotEqual(client.token(), old)
        self.assertEqual(client.request('POST', '/api/auth/logout')[0], 200)

    def test_unauthenticated_access_is_401(self):
        client = Client(self.base)
        client.token()
        self.assertEqual(client.request('GET', '/api/admin/users')[0], 401)
        self.assertEqual(client.request('POST', '/api/events', self.event())[0], 401)

    def test_wrong_role_is_403(self):
        client, _, _ = self.signup()
        self.assertEqual(client.request('GET', '/api/admin/users')[0], 403)

    def test_reviews_of_missing_event_return_404(self):
        self.assertEqual(Client(self.base).request('GET', '/api/events/' + str(uuid.uuid4()) + '/reviews')[0], 404)

    def test_post_review_to_missing_event_returns_404(self):
        client, _, _ = self.signup()
        self.assertEqual(client.request('POST', '/api/events/' + str(uuid.uuid4()) + '/reviews',
                         {'rating': 5, 'comment': 'Test review'})[0], 404)

    def test_foreign_owner_is_403_and_missing_is_404(self):
        owner, _, _ = self.signup()
        other, _, _ = self.signup()
        event_id = owner.request('POST', '/api/events', self.event())[1]['id']
        other.request('POST', '/api/events', self.event())  # organizer role
        self.assertEqual(other.request('DELETE', '/api/events/' + event_id)[0], 403)
        self.assertEqual(owner.request('DELETE', '/api/events/' + str(uuid.uuid4()))[0], 404)

    def test_role_revocation_applies_to_open_session(self):
        client, user, _ = self.signup()
        self.sql(f"USE sbor; INSERT INTO user_roles(id,user_id,role) VALUES(UUID(),'{user['id']}','admin');")
        self.assertEqual(client.request('GET', '/api/admin/users')[0], 200)
        self.sql(f"USE sbor; DELETE FROM user_roles WHERE user_id='{user['id']}' AND role='admin';")
        self.assertEqual(client.request('GET', '/api/admin/users')[0], 403)

    def test_sql_injection_and_sort_whitelist(self):
        client = Client(self.base)
        query = urllib.parse.urlencode({'q': "' OR 1=1 --", 'sort': 'title; DROP TABLE accounts',
                                        'dir': 'DESC; DROP TABLE events', 'limit': 1})
        status, data, _ = client.request('GET', '/api/events?' + query)
        self.assertEqual(status, 200)
        self.assertEqual(data['items'], [])
        self.assertEqual(self.sql("USE sbor; SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='sbor' AND table_name IN ('events','accounts');"), '2')

    def test_limit_offset_are_native_integer_parameters(self):
        status, data, _ = Client(self.base).request('GET', '/api/events?limit=1&page=2&sort=price&dir=DESC')
        self.assertEqual(status, 200)
        self.assertEqual(data['limit'], 1)
        self.assertEqual(data['page'], 2)
        self.assertEqual(len(data['items']), 1)

    def test_validation_rejects_invalid_types_dates_and_ranges(self):
        client, _, _ = self.signup()
        cases = [{'title': ['bad']}, {'category': 'invalid'}, {'capacity': 1.5}, {'capacity': 100001},
                 {'price': -1}, {'lat': 91}, {'lng': 181}, {'is_published': 'invalid'},
                 {'starts_at': '2026-02-30T10:00'}, {'starts_at': 'tomorrow'},
                 {'cover_url': 'javascript:alert(1)'}]
        for change in cases:
            with self.subTest(field=next(iter(change))):
                self.assertEqual(client.request('POST', '/api/events', self.event(**change))[0], 422)
        self.assertEqual(client.request('GET', '/api/events/' + 'x' * 36)[0], 404)
        self.assertEqual(client.request('GET', '/api/events/' + 'a' * 36)[0], 400)

    def test_password_length_is_validated(self):
        client = Client(self.base)
        client.token()
        for password in ['short', 'a' * 73, 'a' * 8 + '\x00']:
            self.assertEqual(client.request('POST', '/api/auth/register',
                             {'email': 'invalid@example.test', 'password': password, 'full_name': 'Test Person'})[0], 422)

    def test_event_crud_and_capacity_registration(self):
        owner, _, _ = self.signup()
        status, data, _ = owner.request('POST', '/api/events', self.event(capacity=1))
        self.assertEqual(status, 201)
        path = '/api/events/' + data['id']
        self.assertEqual(owner.request('PUT', path, self.event(capacity=1, title='Updated event'))[0], 200)
        self.assertEqual(owner.request('GET', path)[1]['title'], 'Updated event')
        participant, _, _ = self.signup()
        other, _, _ = self.signup()
        self.assertEqual(participant.request('POST', path + '/register')[0], 201)
        self.assertEqual(participant.request('POST', path + '/register')[0], 409)
        self.assertEqual(other.request('POST', path + '/register')[0], 409)
        self.assertEqual(owner.request('GET', path)[1]['free_seats'], 0)
        self.assertEqual(owner.request('DELETE', path)[0], 200)
        self.assertEqual(owner.request('GET', path)[0], 404)

    def test_xss_is_json_and_csv_formulas_are_escaped(self):
        owner, user, _ = self.signup()
        self.sql(f"USE sbor; INSERT INTO user_roles(id,user_id,role) VALUES(UUID(),'{user['id']}','admin');")
        text = '<script>alert(1)</script>'
        path = '/api/events/' + owner.request('POST', '/api/events', self.event(title=text))[1]['id']
        status, data, headers = owner.request('GET', path)
        self.assertEqual(status, 200)
        self.assertEqual(data['title'], text)
        self.assertIn('application/json', headers['Content-Type'])
        owner.request('POST', '/api/events', self.event(title=' =HYPERLINK("test")'))
        status, csv, _ = owner.request('GET', '/api/report/attendance.csv')
        self.assertEqual(status, 200)
        self.assertIn("'=HYPERLINK", csv)

    def test_database_errors_are_generic_and_logged(self):
        env = dict(os.environ, DB_DSN=f'mysql:unix_socket={self.socket};dbname=missing_test_database;charset=utf8mb4',
                   DB_USER='root', DB_PASSWORD='', SYNC_AUTO='0')
        client = Client(self.start_api(env))
        status, data, _ = client.request('GET', '/api/events')
        self.assertEqual(status, 500)
        self.assertEqual(data, {'error': 'Внутренняя ошибка сервиса'})
        log = (self.folder / 'php-errors.log').read_text()
        self.assertIn('missing_test_database', log)
        self.assertIn('#0', log)

    def test_legacy_sync_cannot_bypass_csrf_or_admin(self):
        client = Client(self.base)
        self.assertEqual(client.request('GET', '/sync.php')[0], 404)
        self.assertEqual(client.request('POST', '/api/admin/sync')[0], 403)
        client.token()
        self.assertEqual(client.request('POST', '/api/admin/sync')[0], 401)
        client, user, _ = self.signup()
        self.assertEqual(client.request('POST', '/api/admin/sync')[0], 403)
        self.sql(f"USE sbor; INSERT INTO user_roles(id,user_id,role) VALUES(UUID(),'{user['id']}','admin');")
        self.assertEqual(client.request('POST', '/api/admin/sync')[0], 410)

    def test_json_array_rejected_after_csrf(self):
        client = Client(self.base)
        self.assertEqual(client.request('POST', '/api/events', [1, 2])[0], 403)
        client.token()
        self.assertEqual(client.request('POST', '/api/events', [1, 2])[0], 400)

    def test_admin_email_allowlist_and_self_revocation(self):
        client, user, _ = self.signup(email='admin-test@example.test')
        self.assertEqual(user['role'], 'admin')
        self.assertEqual(client.request('PATCH', '/api/admin/users/' + user['id'] + '/role',
                         {'role': 'admin', 'grant': False})[0], 422)

    def test_admin_email_regains_admin_on_login(self):
        _, user, email = self.signup(email='admin-login@example.test')
        self.sql(f"USE sbor; DELETE FROM user_roles WHERE user_id='{user['id']}' AND role='admin'")
        client = Client(self.base)
        client.token()
        status, data, _ = client.request('POST', '/api/auth/login', {'email': email, 'password': ' Test-pass-42 '})
        self.assertEqual(status, 200)
        self.assertEqual(data['user']['role'], 'admin')

    def test_role_and_grant_validation(self):
        client, user, _ = self.signup()
        self.sql(f"USE sbor; INSERT INTO user_roles(id,user_id,role) VALUES(UUID(),'{user['id']}','admin');")
        path = '/api/admin/users/' + user['id'] + '/role'
        self.assertEqual(client.request('PATCH', path, {'role': 'invalid'})[0], 422)
        self.assertEqual(client.request('PATCH', path, {'role': 'user', 'grant': 'invalid'})[0], 422)

    def test_csv_escapes_leading_whitespace_and_control_characters(self):
        # Directly exercise CSV response without Validator::str trimming titles first.
        code = (f"require '{ROOT}/api-php/src/CoreSec.php'; require '{ROOT}/api-php/src/Response.php'; "
                "Sbor\\Response::csv('test.csv', ['cell'], [[' =1+1'], [\"\\t=1\"], ['@SUM(1)'], ['safe']]);")
        result = subprocess.run(['php', '-r', code], text=True, capture_output=True, check=True)
        import csv
        import io
        cells = [row[0] for row in csv.reader(io.StringIO(result.stdout))][1:]
        self.assertEqual(cells, ["' =1+1", "'\t=1", "'@SUM(1)", 'safe'])

    def test_error_logs_migration_is_additive_and_repeatable(self):
        before = self.sql('USE sbor; SELECT COUNT(*) FROM profiles; SELECT COUNT(*) FROM events;')
        for _ in range(2):
            self.sql((ROOT / 'database/migrations/002_error_logs.sql').read_text())
        self.assertEqual(self.sql('USE sbor; SELECT COUNT(*) FROM profiles; SELECT COUNT(*) FROM events;'), before)
        self.assertEqual(self.sql("USE sbor; SHOW TABLES LIKE 'error_logs';"), 'error_logs')

    def test_participant_ticket_review_checkin_and_cancel_flow(self):
        owner, _, _ = self.signup()
        event_id = owner.request('POST', '/api/events', self.event(title='Participant flow'))[1]['id']
        participant, _, _ = self.signup()
        self.assertEqual(participant.request('POST', f'/api/events/{event_id}/register')[0], 201)
        status, registration, _ = participant.request('GET', f'/api/me/registrations/{event_id}')
        self.assertEqual(status, 200)
        ticket = registration['registration']
        tickets = participant.request('GET', '/api/me/tickets')[1]['items']
        self.assertTrue(any(item['registration']['id'] == ticket['id'] for item in tickets))
        self.assertEqual(participant.request('POST', f'/api/events/{event_id}/reviews',
                         {'rating': 5, 'comment': 'Отличное мероприятие'})[0], 201)
        reviews = participant.request('GET', f'/api/events/{event_id}/reviews')[1]['items']
        self.assertEqual(reviews[0]['author'], 'Test Person')
        manage = owner.request('GET', f'/api/me/events/{event_id}')[1]
        self.assertEqual(manage['registrations'][0]['attendee'], 'Test Person')
        check = owner.request('POST', '/api/checkin', {'ticket_code': ticket['ticket_code']})
        self.assertEqual(check[0], 200)
        self.assertFalse(check[1]['already'])
        self.assertTrue(owner.request('POST', '/api/checkin', {'ticket_code': ticket['ticket_code']})[1]['already'])
        self.assertEqual(participant.request('DELETE', '/api/registrations/' + ticket['id'])[0], 200)
        self.assertEqual(owner.request('GET', '/api/events/' + event_id)[1]['free_seats'], 2)

    def test_admin_lists_logs_and_backup_lifecycle(self):
        admin, admin_user, _ = self.signup()
        self.sql(f"USE sbor; INSERT INTO user_roles(id,user_id,role) VALUES(UUID(),'{admin_user['id']}','admin');")
        event_id = admin.request('POST', '/api/events', self.event(title='Admin API event'))[1]['id']
        listing = admin.request('GET', '/api/admin/events?q=Admin%20API&page=1&limit=10')[1]
        self.assertTrue(any(row['id'] == event_id for row in listing['items']))
        self.assertEqual(admin.request('PATCH', '/api/events/' + event_id, {'is_published': False})[0], 200)
        self.assertFalse(admin.request('GET', '/api/events/' + event_id)[1]['is_published'])
        users = admin.request('GET', '/api/admin/users?q=Test%20Person&page=1&limit=10')[1]
        self.assertIn('items', users)
        guest = Client(self.base)
        guest.token()
        self.assertEqual(guest.request('POST', '/api/logs', {'source': 'test', 'message': 'Test client error'})[0], 201)
        logs = admin.request('GET', '/api/admin/logs?page=1&limit=100')[1]
        row = next(item for item in logs['items'] if item['message'] == 'Test client error')
        self.assertEqual(admin.request('DELETE', '/api/admin/logs/' + row['id'])[0], 200)
        created = admin.request('POST', '/api/admin/backups')
        self.assertEqual(created[0], 201)
        name = created[1]['item']['name']
        try:
            names = [item['name'] for item in admin.request('GET', '/api/admin/backups')[1]['items']]
            self.assertIn(name, names)
            status, dump, headers = admin.request('GET', '/api/admin/backups/' + name)
            self.assertEqual(status, 200)
            self.assertIn('application/sql', headers['Content-Type'])
            self.assertIn('SET NAMES utf8mb4', dump)
        finally:
            admin.request('DELETE', '/api/admin/backups/' + name)
        self.assertEqual(admin.request('GET', '/api/admin/backups/' + name)[0], 404)


if __name__ == '__main__':
    unittest.main(verbosity=2)
