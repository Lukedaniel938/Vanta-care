<?php
/* =========================================================
   Lumen (OTA-Portal) – Server-API
   PHP 7.4+ mit PDO SQLite. Alle Rechte werden hier geprüft.
   ========================================================= */
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

set_exception_handler(function ($e) {
  error_log('[schulportal] ' . $e);
  if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
  echo json_encode(['ok' => false, 'error' => 'Interner Serverfehler. Details stehen im PHP-Fehlerprotokoll.']);
  exit;
});

const PERMS = ['timetable_edit', 'grades_edit', 'absences_edit', 'teams_create', 'teams_post', 'visits_edit', 'users_manage', 'curriculum_edit', 'placements_edit', 'reports_edit', 'comm_send', 'files_manage', 'applicants_manage', 'cash_manage', 'books_manage'];
const ROLE_DEFAULTS = [
  'admin'    => ['timetable_edit' => true, 'grades_edit' => true, 'absences_edit' => true, 'teams_create' => true, 'teams_post' => true, 'visits_edit' => true, 'users_manage' => true, 'curriculum_edit' => true, 'placements_edit' => true, 'reports_edit' => true, 'comm_send' => true, 'files_manage' => true, 'applicants_manage' => true, 'cash_manage' => true, 'books_manage' => true],
  'lehrer'   => ['timetable_edit' => true, 'grades_edit' => true, 'absences_edit' => true, 'teams_create' => true, 'teams_post' => true, 'visits_edit' => true, 'users_manage' => false, 'curriculum_edit' => true, 'placements_edit' => true, 'reports_edit' => true, 'comm_send' => true, 'files_manage' => true, 'applicants_manage' => false, 'cash_manage' => false, 'books_manage' => false],
  'developer' => ['timetable_edit' => true, 'grades_edit' => false, 'absences_edit' => false, 'teams_create' => true, 'teams_post' => true, 'visits_edit' => true, 'users_manage' => true, 'curriculum_edit' => true, 'placements_edit' => true, 'reports_edit' => false, 'comm_send' => true, 'files_manage' => false, 'applicants_manage' => true, 'cash_manage' => true, 'books_manage' => true],
  'schueler' => ['timetable_edit' => false, 'grades_edit' => false, 'absences_edit' => false, 'teams_create' => false, 'teams_post' => false, 'visits_edit' => false, 'users_manage' => false, 'curriculum_edit' => false, 'placements_edit' => false, 'reports_edit' => false, 'comm_send' => false, 'files_manage' => false, 'applicants_manage' => false, 'cash_manage' => false, 'books_manage' => false],
];
const ROLE_NAMES = ['admin' => 'Verwaltung', 'developer' => 'Entwicklung', 'lehrer' => 'Lehrkraft', 'schueler' => 'Schüler*in'];
const EVENT_TYPES = ['Klausur', 'Prüfung', 'Praxiseinsatz', 'Exkursion', 'Veranstaltung', 'Ferien / frei', 'Meeting / Besprechung', 'Fortbildung', 'Konferenz', 'Privat', 'Sonstiges'];
const TT_STATUS = ['', 'entfaellt', 'vertretung', 'raum', 'lernfrei'];
const VISIT_STATUS = ['geplant', 'durchgefuehrt', 'abgesagt'];
const PRACTICE_AREAS = [
  ['k' => 'allg', 'n' => 'Allgemein- und Viszeralchirurgie', 'min' => 480], ['k' => 'trauma', 'n' => 'Traumatologie / Orthopädie', 'min' => 480],
  ['k' => 'gyn', 'n' => 'Gynäkologie / Urologie', 'min' => 200], ['k' => 'orient', 'n' => 'Optionaler Orientierungseinsatz', 'min' => 160, 'opt' => true, 'noPa' => true],
  ['k' => 'wp1', 'n' => 'Wahlpflichteinsatz 1', 'min' => 200], ['k' => 'wp2', 'n' => 'Wahlpflichteinsatz 2', 'min' => 200],
  ['k' => 'zna', 'n' => 'Zentrale Notaufnahme', 'min' => 200], ['k' => 'ambop', 'n' => 'Ambulantes Operieren', 'min' => 120],
  ['k' => 'anae', 'n' => 'Anästhesie', 'min' => 140], ['k' => 'aemp', 'n' => 'AEMP (Zentralsterilisation)', 'min' => 80],
  ['k' => 'endo', 'n' => 'Endoskopie / Herzkatheterlabor', 'min' => 120], ['k' => 'station', 'n' => 'Stationseinsatz', 'min' => 120],
  ['k' => 'nacht', 'n' => 'Nachtdienst', 'min' => 80, 'max' => 120, 'noPa' => true],
];
const PDOC_KINDS = ['einsatz', 'testat', 'bericht'];
const PDOC_STATUS = ['entwurf', 'eingereicht', 'geprueft'];
const ABS_TYPES = ['Krank', 'Krank (mit AU)', 'Entschuldigt', 'Unentschuldigt'];
const DEFAULT_SLOTS = [['08:00','08:45'],['08:45','09:30'],['09:45','10:30'],['10:30','11:15'],['11:30','12:15'],['12:15','13:00'],['13:45','14:30'],['14:30','15:15']];
const LOCK_WINDOW = 300;  // Sekunden
const LOCK_USER = 5;      // Fehlversuche pro Benutzername
const LOCK_IP = 20;       // Fehlversuche pro IP

/* ---------- Ausgabe ---------- */
/* v55: JSON-Antworten ab 1 KB komprimiert ausliefern (spart bei großen Antworten ~80 % Datenvolumen) */
function send_json(string $j): void {
  $ae = (string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '');
  if (strlen($j) > 1024 && function_exists('gzencode') && stripos($ae, 'gzip') !== false && !ini_get('zlib.output_compression') && !headers_sent()) {
    $gz = gzencode($j, 5); if ($gz !== false) { header('Content-Encoding: gzip'); header('Vary: Accept-Encoding'); header('Content-Length: ' . strlen($gz)); echo $gz; return; }
  }
  echo $j;
}
function out(array $data = [], int $code = 200): void { http_response_code($code); send_json(json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE)); exit; }
function fail(string $msg, int $code = 400, array $extra = []): void { http_response_code($code); echo json_encode(['ok' => false, 'error' => $msg] + $extra, JSON_UNESCAPED_UNICODE); exit; }

/* ---------- Datenbank ---------- */
function protect_dir(string $dir): void {
  if (!file_exists($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
  if (!file_exists($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
}
function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) fail('Auf dem Server fehlt die PHP-Erweiterung „pdo_sqlite“.', 500);
  foreach ([DATA_DIR, DATA_DIR . '/files'] as $d) {
    if (!is_dir($d) && !@mkdir($d, 0750, true)) fail('Der Datenordner kann nicht angelegt werden. Bitte Schreibrechte für den Ordner prüfen.', 500);
    protect_dir($d);
  }
  if (!is_writable(DATA_DIR)) fail('Der Datenordner ist nicht beschreibbar. Bitte Rechte prüfen (z. B. 750 oder 755).', 500);
  $pdo = new PDO('sqlite:' . DATA_DIR . '/schulportal.sqlite');
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
  try { $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA synchronous = NORMAL;'); } catch (Throwable $e) { /* WAL nicht verfügbar – Standardmodus */ }
  migrate($pdo);
  return $pdo;
}
function migrate(PDO $pdo): void {
  $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
  if ($v < 1) $pdo->exec("
    CREATE TABLE users (id TEXT PRIMARY KEY, username TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT NOT NULL, role TEXT NOT NULL,
      pw_hash TEXT NOT NULL, perms TEXT NOT NULL DEFAULT '{}', active INTEGER NOT NULL DEFAULT 1, created TEXT NOT NULL, last_login TEXT);
    CREATE TABLE sessions (token_hash TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      expires INTEGER NOT NULL, remember INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL);
    CREATE TABLE login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, ip TEXT, at INTEGER NOT NULL);
    CREATE TABLE teams (id TEXT PRIMARY KEY, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', owner TEXT, created TEXT NOT NULL);
    CREATE TABLE team_members (team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, PRIMARY KEY (team_id, user_id));
    CREATE TABLE timetable (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, day INTEGER NOT NULL, slot INTEGER NOT NULL,
      subject TEXT NOT NULL, teacher_id TEXT, room TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '');
    CREATE TABLE grades (id TEXT PRIMARY KEY, kind TEXT NOT NULL, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, gkey TEXT NOT NULL,
      type TEXT NOT NULL, value REAL NOT NULL, weight REAL NOT NULL DEFAULT 1, date TEXT NOT NULL, comment TEXT NOT NULL DEFAULT '', assessor TEXT NOT NULL DEFAULT '',
      by_id TEXT, updated TEXT NOT NULL);
    CREATE TABLE absences (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, from_d TEXT NOT NULL, to_d TEXT NOT NULL,
      type TEXT NOT NULL, area TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', by_id TEXT, updated TEXT NOT NULL);
    CREATE TABLE posts (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, author_id TEXT, title TEXT NOT NULL, body TEXT NOT NULL, date TEXT NOT NULL);
    CREATE TABLE team_msgs (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, author_id TEXT, text TEXT NOT NULL, date TEXT NOT NULL);
    CREATE TABLE files (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, uploader_id TEXT, name TEXT NOT NULL,
      size INTEGER NOT NULL, mime TEXT NOT NULL, stored TEXT NOT NULL, date TEXT NOT NULL);
    CREATE TABLE dms (id TEXT PRIMARY KEY, from_id TEXT, to_id TEXT, text TEXT NOT NULL, date TEXT NOT NULL, read INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE seen (user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, at TEXT NOT NULL, PRIMARY KEY (user_id, team_id));
    CREATE TABLE pw_requests (id TEXT PRIMARY KEY, user_id TEXT NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE, note TEXT NOT NULL DEFAULT '', date TEXT NOT NULL);
    CREATE INDEX idx_tm ON team_members(user_id);
    CREATE INDEX idx_msgs ON team_msgs(team_id, date);
    CREATE INDEX idx_dms ON dms(from_id, to_id);
    CREATE INDEX idx_grades ON grades(student_id);
    CREATE INDEX idx_login ON login_attempts(username, at);
    PRAGMA user_version = 1;
  ");
  if ($v < 2) $pdo->exec("
    CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS folders (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, parent_id TEXT,
      name TEXT NOT NULL, created_by TEXT, created TEXT NOT NULL);
    ALTER TABLE files ADD COLUMN folder_id TEXT;
    PRAGMA user_version = 2;
  ");
  if ($v < 3) $pdo->exec("
    ALTER TABLE teams ADD COLUMN parent_id TEXT;
    ALTER TABLE timetable ADD COLUMN week TEXT;
    UPDATE timetable SET week = " . $pdo->quote(date('o-\\WW')) . " WHERE week IS NULL;
    CREATE INDEX IF NOT EXISTS idx_tt_week ON timetable(team_id, week);
    ALTER TABLE absences ADD COLUMN status TEXT NOT NULL DEFAULT 'confirmed';
    ALTER TABLE absences ADD COLUMN reported_at TEXT;
    ALTER TABLE absences ADD COLUMN decided_by TEXT;
    ALTER TABLE absences ADD COLUMN decided_at TEXT;
    ALTER TABLE absences ADD COLUMN decision_note TEXT NOT NULL DEFAULT '';
    PRAGMA user_version = 3;
  ");
  if ($v < 4) $pdo->exec("
    ALTER TABLE users ADD COLUMN prefs TEXT NOT NULL DEFAULT '{}';
    ALTER TABLE timetable ADD COLUMN status TEXT NOT NULL DEFAULT '';
    ALTER TABLE posts ADD COLUMN pinned INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE posts ADD COLUMN need_ack INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE posts ADD COLUMN poll TEXT;
    CREATE TABLE IF NOT EXISTS post_acks (post_id TEXT NOT NULL REFERENCES posts(id) ON DELETE CASCADE, user_id TEXT NOT NULL, at TEXT NOT NULL, PRIMARY KEY (post_id, user_id));
    CREATE TABLE IF NOT EXISTS poll_votes (post_id TEXT NOT NULL REFERENCES posts(id) ON DELETE CASCADE, user_id TEXT NOT NULL, choices TEXT NOT NULL, at TEXT NOT NULL, PRIMARY KEY (post_id, user_id));
    CREATE TABLE IF NOT EXISTS events (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, title TEXT NOT NULL, type TEXT NOT NULL,
      date TEXT NOT NULL, date_to TEXT, start TEXT NOT NULL DEFAULT '', end_t TEXT NOT NULL DEFAULT '', location TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', created_by TEXT, created TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS assignments (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, title TEXT NOT NULL, body TEXT NOT NULL DEFAULT '',
      due TEXT NOT NULL, created_by TEXT, created TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS submissions (id TEXT PRIMARY KEY, assignment_id TEXT NOT NULL REFERENCES assignments(id) ON DELETE CASCADE,
      student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, text TEXT NOT NULL DEFAULT '', file_name TEXT, file_size INTEGER, file_stored TEXT,
      submitted_at TEXT NOT NULL, feedback TEXT NOT NULL DEFAULT '', feedback_by TEXT, feedback_at TEXT, UNIQUE (assignment_id, student_id));
    CREATE INDEX IF NOT EXISTS idx_events ON events(team_id, date);
    PRAGMA user_version = 4;
  ");
  if ($v < 5) $pdo->exec("
    CREATE TABLE events_new (id TEXT PRIMARY KEY, team_id TEXT REFERENCES teams(id) ON DELETE CASCADE, scope TEXT NOT NULL DEFAULT 'team', title TEXT NOT NULL, type TEXT NOT NULL,
      date TEXT NOT NULL, date_to TEXT, start TEXT NOT NULL DEFAULT '', end_t TEXT NOT NULL DEFAULT '', location TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', created_by TEXT, created TEXT NOT NULL);
    INSERT INTO events_new (id, team_id, scope, title, type, date, date_to, start, end_t, location, note, created_by, created)
      SELECT id, team_id, 'team', title, type, date, date_to, start, end_t, location, note, created_by, created FROM events;
    DROP TABLE events;
    ALTER TABLE events_new RENAME TO events;
    CREATE INDEX IF NOT EXISTS idx_events2 ON events(team_id, date);
    ALTER TABLE timetable ADD COLUMN color TEXT NOT NULL DEFAULT '';
    ALTER TABLE dms ADD COLUMN read_at TEXT;
    CREATE TABLE IF NOT EXISTS chat_seen (user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, at TEXT NOT NULL, PRIMARY KEY (user_id, team_id));
    CREATE TABLE IF NOT EXISTS visits (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, date TEXT NOT NULL, time TEXT NOT NULL DEFAULT '',
      location TEXT NOT NULL DEFAULT '', area TEXT NOT NULL DEFAULT '', teacher_id TEXT, note TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'geplant', created_by TEXT, created TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_visits ON visits(student_id, date);
    ALTER TABLE users ADD COLUMN avatar TEXT;
    ALTER TABLE teams ADD COLUMN avatar TEXT;
    PRAGMA user_version = 5;
  ");
  if ($v < 6) $pdo->exec("
    CREATE TABLE IF NOT EXISTS practice_hours (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, date TEXT NOT NULL, area TEXT NOT NULL,
      hours REAL NOT NULL, pa_hours REAL NOT NULL DEFAULT 0, signer TEXT NOT NULL DEFAULT '', pa_signer TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '',
      verified_by TEXT, verified_at TEXT, created_by TEXT, created TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_ph ON practice_hours(student_id, area, date);
    CREATE TABLE IF NOT EXISTS pdocs (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, kind TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
      data TEXT NOT NULL DEFAULT '{}', meta TEXT NOT NULL DEFAULT '{}', status TEXT NOT NULL DEFAULT 'entwurf', created_by TEXT, created TEXT NOT NULL, updated TEXT NOT NULL,
      updated_by TEXT, verified_by TEXT, verified_at TEXT);
    CREATE INDEX IF NOT EXISTS idx_pdocs ON pdocs(student_id);
    CREATE TABLE IF NOT EXISTS pimages (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, stored TEXT NOT NULL, created TEXT NOT NULL);
    PRAGMA user_version = 6;
  ");
  if ($v < 7) {
    $pdo->exec("
      ALTER TABLE practice_hours ADD COLUMN shift TEXT NOT NULL DEFAULT '';
      CREATE TABLE IF NOT EXISTS practice_pa (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, date TEXT NOT NULL, area TEXT NOT NULL,
        hours REAL NOT NULL, title TEXT NOT NULL, descr TEXT NOT NULL DEFAULT '', signer TEXT NOT NULL DEFAULT '', verified_by TEXT, verified_at TEXT, created_by TEXT, created TEXT NOT NULL);
      CREATE INDEX IF NOT EXISTS idx_pa ON practice_pa(student_id, area, date);
    ");
    /* bisherige PA-Stunden der Einsatztage als eigene Praxisanleitungen übernehmen */
    foreach ($pdo->query('SELECT * FROM practice_hours WHERE pa_hours > 0')->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $pdo->prepare('INSERT INTO practice_pa (id, student_id, date, area, hours, title, descr, signer, verified_by, verified_at, created_by, created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([bin2hex(random_bytes(8)), $r['student_id'], $r['date'], $r['area'], $r['pa_hours'], 'Praxisanleitung', '', $r['pa_signer'], $r['verified_by'], $r['verified_at'], $r['created_by'], $r['created']]);
    }
    $pdo->exec('UPDATE practice_hours SET pa_hours = 0, pa_signer = \'\'; PRAGMA user_version = 7;');
  }
  if ($v < 8) $pdo->exec("
    ALTER TABLE grades ADD COLUMN ks INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE users ADD COLUMN folder_meta TEXT NOT NULL DEFAULT '{}';
    ALTER TABLE practice_hours ADD COLUMN sig_id TEXT;
    ALTER TABLE practice_pa ADD COLUMN sig_id TEXT;
    CREATE TABLE IF NOT EXISTS signatures (id TEXT PRIMARY KEY, student_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, kind TEXT NOT NULL,
      targets TEXT NOT NULL, part INTEGER NOT NULL DEFAULT -1, summary TEXT NOT NULL, snapshot TEXT, token_hash TEXT UNIQUE, mode TEXT NOT NULL, expires INTEGER NOT NULL,
      status TEXT NOT NULL DEFAULT 'offen', signer_name TEXT, signer_role TEXT, stored TEXT, signed_at TEXT, ip TEXT, created_by TEXT, created TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_sig ON signatures(student_id);
    PRAGMA user_version = 8;
  ");
  if ($v < 9) {
    $pdo->exec('ALTER TABLE absences ADD COLUMN hours REAL NOT NULL DEFAULT 0');
    /* bestehende Fehlzeiten: 8 Stunden je Werktag als Startwert */
    $up = $pdo->prepare('UPDATE absences SET hours = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, from_d, to_d FROM absences')->fetchAll(PDO::FETCH_ASSOC) as $r) $up->execute([workdays_php($r['from_d'], $r['to_d']) * 8, $r['id']]);
    $pdo->exec('PRAGMA user_version = 9;');
  }
  if ($v < 10) $pdo->exec("
    ALTER TABLE users ADD COLUMN email TEXT NOT NULL DEFAULT '';
    ALTER TABLE timetable ADD COLUMN unit_id TEXT;
    ALTER TABLE signatures ADD COLUMN comment TEXT NOT NULL DEFAULT '';
    CREATE TABLE IF NOT EXISTS records (id TEXT PRIMARY KEY, kind TEXT NOT NULL, owner TEXT, data TEXT NOT NULL, created TEXT NOT NULL, updated TEXT NOT NULL, by_id TEXT);
    CREATE INDEX IF NOT EXISTS idx_rec ON records(kind, owner);
    CREATE TABLE IF NOT EXISTS rfiles (id TEXT PRIMARY KEY, owner_kind TEXT NOT NULL, owner_id TEXT NOT NULL, name TEXT NOT NULL, category TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL,
      mime TEXT NOT NULL, stored TEXT NOT NULL, by_id TEXT, date TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_rfiles ON rfiles(owner_kind, owner_id);
    PRAGMA user_version = 10;
  ");
  if ($v < 11) $pdo->exec("ALTER TABLE events ADD COLUMN busy INTEGER NOT NULL DEFAULT 0; PRAGMA user_version = 11;");
  if ($v < 12) $pdo->exec("
    CREATE TABLE IF NOT EXISTS ms_links (user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, oid TEXT NOT NULL UNIQUE, upn TEXT NOT NULL DEFAULT '', tok TEXT NOT NULL DEFAULT '',
      expires INTEGER NOT NULL DEFAULT 0, last_sync TEXT, created TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS ms_pending (state TEXT PRIMARY KEY, mode TEXT NOT NULL, user_id TEXT, verifier TEXT NOT NULL, at INTEGER NOT NULL);
    ALTER TABLE events ADD COLUMN ext_id TEXT;
    ALTER TABLE events ADD COLUMN source TEXT NOT NULL DEFAULT '';
    ALTER TABLE events ADD COLUMN online_url TEXT NOT NULL DEFAULT '';
    CREATE INDEX IF NOT EXISTS idx_ev_ext ON events(created_by, source, ext_id);
    PRAGMA user_version = 12;
  ");
  if ($v < 13) $pdo->exec("ALTER TABLE timetable ADD COLUMN ext_teacher TEXT NOT NULL DEFAULT ''; PRAGMA user_version = 13;");
  if ($v < 14) $pdo->exec("
    ALTER TABLE grades ADD COLUMN ext_id TEXT;
    ALTER TABLE absences ADD COLUMN ext_id TEXT;
    ALTER TABLE timetable ADD COLUMN ext_id TEXT;
    CREATE INDEX IF NOT EXISTS idx_grades_ext ON grades(student_id, ext_id);
    CREATE INDEX IF NOT EXISTS idx_abs_ext ON absences(student_id, ext_id);
    CREATE TABLE IF NOT EXISTS es_links (user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, username TEXT NOT NULL, pw TEXT NOT NULL, opts TEXT NOT NULL DEFAULT '{}',
      last_sync TEXT, last_status TEXT NOT NULL DEFAULT '', last_counts TEXT NOT NULL DEFAULT '', set_by TEXT, created TEXT NOT NULL);
    PRAGMA user_version = 14;
  ");
  if ($v < 15) $pdo->exec("ALTER TABLE visits ADD COLUMN companion TEXT NOT NULL DEFAULT ''; PRAGMA user_version = 15;");
  if ($v < 17 && $v >= 16) $pdo->exec("ALTER TABLE files ADD COLUMN ms_item TEXT; ALTER TABLE files ADD COLUMN ms_etag TEXT; ALTER TABLE folders ADD COLUMN ms_item TEXT; PRAGMA user_version = 17;");
  if ($v < 16) $pdo->exec("
    ALTER TABLE users ADD COLUMN privacy_at TEXT;
    ALTER TABLE users ADD COLUMN privacy_v INTEGER NOT NULL DEFAULT 0;
    CREATE TABLE IF NOT EXISTS signup_requests (id TEXT PRIMARY KEY, first TEXT NOT NULL, last TEXT NOT NULL, username TEXT NOT NULL, pw_hash TEXT NOT NULL, email TEXT NOT NULL DEFAULT '',
      fac_id TEXT, fac_data TEXT NOT NULL DEFAULT '{}', ip TEXT NOT NULL DEFAULT '', created TEXT NOT NULL);
    ALTER TABLE files ADD COLUMN ms_item TEXT; ALTER TABLE files ADD COLUMN ms_etag TEXT; ALTER TABLE folders ADD COLUMN ms_item TEXT;
    PRAGMA user_version = 17;
  ");
  if ($v < 18) $pdo->exec("
    ALTER TABLE users ADD COLUMN funcs TEXT NOT NULL DEFAULT '[]';
    CREATE TABLE IF NOT EXISTS cash_tx (id TEXT PRIMARY KEY, kind TEXT NOT NULL, student_id TEXT, amount INTEGER NOT NULL, date TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
      note TEXT NOT NULL DEFAULT '', by_id TEXT, created TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_cash_student ON cash_tx(student_id);
    PRAGMA user_version = 18;
  ");
  if ($v < 19) $pdo->exec("ALTER TABLE users ADD COLUMN profile TEXT NOT NULL DEFAULT '{}'; PRAGMA user_version = 19;");
  if ($v < 20) {   // v52: neue Marke „Lumen“ – altes Seitenleisten-Logo/-Name einmalig entfernen
    $r = $pdo->query("SELECT value FROM settings WHERE key = 'brand'")->fetch();
    if ($r) { $b = json_decode($r['value'], true); if (is_array($b)) { unset($b['appName'], $b['appLogo'], $b['appLogoV']); $st = $pdo->prepare("UPDATE settings SET value = ? WHERE key = 'brand'"); $st->execute([json_encode($b, JSON_UNESCAPED_UNICODE)]); } }
    $pdo->exec('PRAGMA user_version = 20;');
  }
  if ($v < 21) $pdo->exec("
    CREATE TABLE IF NOT EXISTS reactions (target TEXT NOT NULL, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, emoji TEXT NOT NULL, at TEXT NOT NULL, PRIMARY KEY (target, user_id, emoji));
    CREATE TABLE IF NOT EXISTS comments (id TEXT PRIMARY KEY, target TEXT NOT NULL, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, text TEXT NOT NULL, created TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS idx_comments ON comments(target);
    CREATE TABLE IF NOT EXISTS kudos (id TEXT PRIMARY KEY, from_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, to_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, tag TEXT NOT NULL DEFAULT '', text TEXT NOT NULL, created TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS qa_q (id TEXT PRIMARY KEY, author_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, title TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', tag TEXT NOT NULL DEFAULT '', solved TEXT, created TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS qa_a (id TEXT PRIMARY KEY, q_id TEXT NOT NULL REFERENCES qa_q(id) ON DELETE CASCADE, author_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, body TEXT NOT NULL, created TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS space_todos (id TEXT PRIMARY KEY, team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE, text TEXT NOT NULL, due TEXT, assignee TEXT, done INTEGER NOT NULL DEFAULT 0, done_by TEXT, done_at TEXT, created_by TEXT, created TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS space_notes (team_id TEXT PRIMARY KEY REFERENCES teams(id) ON DELETE CASCADE, body TEXT NOT NULL DEFAULT '', updated TEXT, updated_by TEXT);
    CREATE TABLE IF NOT EXISTS wiki (id TEXT PRIMARY KEY, cat TEXT NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '', seed TEXT, created_by TEXT, created TEXT NOT NULL, updated_by TEXT, updated TEXT);
    CREATE INDEX IF NOT EXISTS idx_wiki ON wiki(cat);
    PRAGMA user_version = 21;
  ");
}
function practice_areas(): array {
  $saved = get_setting('practice_areas', PRACTICE_AREAS); $def = [];
  foreach (PRACTICE_AREAS as $a) $def[$a['k']] = $a;
  foreach ($saved as &$a) { unset($a['opt'], $a['noPa']); if (isset($def[$a['k']])) { if (!empty($def[$a['k']]['opt'])) $a['opt'] = true; if (!empty($def[$a['k']]['noPa'])) $a['noPa'] = true; } }
  unset($a); return $saved;
}
function area_ok(string $k): bool { foreach (programs() as $p) foreach ($p['areas'] as $a) if ($a['k'] === $k) return true; return false; }
function area_def(string $k, string $sid = ''): ?array {
  if ($sid !== '') foreach (program_of_student($sid)['areas'] as $a) if ($a['k'] === $k) return $a;
  foreach (programs() as $p) foreach ($p['areas'] as $a) if ($a['k'] === $k) return $a; return null;
}
/* ---------- Ausbildungsgänge ----------
   Gesetzliche Stundenverteilung der praktischen Ausbildung (Stand 11/2026).
   g = Gruppe (Anzeige), opt = freiwillig, noPa = keine eigenen PA-Stunden, wp = Bezeichnung durch Azubi wählbar */
const OTA_WP = ['Thoraxchirurgie', 'Neurochirurgie', 'HNO', 'Mund-, Kiefer-, Gesichtschirurgie', 'Augenchirurgie', 'Gefäßchirurgie', 'Kinderchirurgie (operative Eingriffe bei Kindern)', 'Herzchirurgie', 'Plastische Chirurgie', 'Handchirurgie'];
const ATA_WP = ['Anästhesie Thoraxchirurgie', 'Anästhesie Neurochirurgie', 'Anästhesie HNO', 'Anästhesie Mund-, Kiefer-, Gesichtschirurgie', 'Anästhesie Augenchirurgie', 'Anästhesie Gefäßchirurgie', 'Kinderanästhesie', 'Geburtshilfliche Anästhesie / Kreißsaal'];
const PROG_FIELDS = ['n', 'short', 'law', 'months', 'theory', 'practice', 'paPct', 'paNote', 'night', 'testat', 'ksName', 'exam', 'notes'];
const PROGRAMS = [
  'ota' => ['n' => 'Operationstechnische Assistenz', 'short' => 'OTA', 'law' => 'ATA-OTA-G · ATA-OTA-APrV (Anlage 3 und 4)', 'months' => 36, 'theory' => 2100, 'practice' => 2500, 'paPct' => 10,
    'paNote' => 'Praxisanleitung geplant und strukturiert; Mindestanteil nach Landesrecht bzw. Ausbildungsplan.', 'night' => [80, 120], 'testat' => true,
    'ksName' => 'Kompetenzschwerpunkt', 'ks' => ['KS I', 'KS II', 'KS III', 'KS IV', 'KS V', 'KS VI', 'KS VII', 'KS VIII'],
    'subjects' => ['Anatomie & Physiologie', 'Hygiene & Mikrobiologie', 'Instrumentenkunde', 'Chirurgische Fachgebiete', 'Anästhesie', 'Pflege & Patientenbetreuung', 'Medizinprodukte & Sterilgut', 'Recht & Berufskunde', 'Notfallmanagement', 'Kommunikation', 'Pharmakologie'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil.', 'notes' => ['Orientierungseinsatz (80 Std.) ist freiwillig; freie Stunden erhöhen die Stunden zur freien Verteilung.', 'Wahlpflichteinsätze: 400 Std., mindestens 200 Std. je Disziplin.', 'Nachtdienst ab dem 2. Ausbildungsdrittel: 80–120 Std. unter unmittelbarer Aufsicht (§ 6 ATA-OTA-APrV).']],
  'ata' => ['n' => 'Anästhesietechnische Assistenz', 'short' => 'ATA', 'law' => 'ATA-OTA-G · ATA-OTA-APrV (Anlage 1 und 2)', 'months' => 36, 'theory' => 2100, 'practice' => 2500, 'paPct' => 10,
    'paNote' => 'Praxisanleitung geplant und strukturiert; Mindestanteil nach Landesrecht bzw. Ausbildungsplan.', 'night' => [80, 120], 'testat' => true,
    'ksName' => 'Kompetenzschwerpunkt', 'ks' => ['KS I', 'KS II', 'KS III', 'KS IV', 'KS V', 'KS VI', 'KS VII', 'KS VIII'],
    'subjects' => ['Anatomie & Physiologie', 'Anästhesiologie', 'Pharmakologie', 'Hygiene & Mikrobiologie', 'Medizinprodukte & Gerätekunde', 'Notfall- und Intensivmedizin', 'Schmerztherapie', 'Pflege & Patientenbetreuung', 'Recht & Berufskunde', 'Kommunikation'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil.', 'notes' => ['Orientierungseinsatz (80 Std.) ist freiwillig.', 'Wahlpflichteinsätze: 400 Std., mindestens 100 Std. je Disziplin.', 'Nachtdienst ab dem 2. Ausbildungsdrittel: 80–120 Std. (§ 6 ATA-OTA-APrV).'],
    'areas' => [
      ['k' => 'orient', 'n' => 'Berufsspezifischer Orientierungseinsatz', 'min' => 80, 'opt' => true, 'noPa' => true],
      ['k' => 'a_visz', 'n' => 'Anästhesie in der Viszeralchirurgie', 'min' => 280, 'g' => 'Allgemeine Pflichteinsätze'], ['k' => 'a_uch', 'n' => 'Anästhesie Unfallchirurgie / Orthopädie', 'min' => 280, 'g' => 'Allgemeine Pflichteinsätze'],
      ['k' => 'a_gyn', 'n' => 'Anästhesie Gynäkologie / Urologie', 'min' => 220, 'g' => 'Allgemeine Pflichteinsätze'], ['k' => 'a_amb', 'n' => 'Anästhesie im ambulanten Kontext', 'min' => 100, 'g' => 'Allgemeine Pflichteinsätze'],
      ['k' => 'a_awr', 'n' => 'Aufwacheinheiten', 'min' => 240, 'g' => 'Allgemeine Pflichteinsätze'],
      ['k' => 'wp1', 'n' => 'Wahlpflichteinsatz 1', 'min' => 100, 'wp' => true, 'g' => 'Wahlpflicht', 'choices' => ATA_WP, 'choiceMode' => 'suggest', 'noRepeat' => true], ['k' => 'wp2', 'n' => 'Wahlpflichteinsatz 2', 'min' => 100, 'wp' => true, 'g' => 'Wahlpflicht', 'choices' => ATA_WP, 'choiceMode' => 'suggest', 'noRepeat' => true],
      ['k' => 'wp3', 'n' => 'Wahlpflichteinsatz 3', 'min' => 100, 'wp' => true, 'g' => 'Wahlpflicht', 'choices' => ATA_WP, 'choiceMode' => 'suggest', 'noRepeat' => true], ['k' => 'wp4', 'n' => 'Wahlpflichteinsatz 4', 'min' => 100, 'wp' => true, 'g' => 'Wahlpflicht', 'choices' => ATA_WP, 'choiceMode' => 'suggest', 'noRepeat' => true],
      ['k' => 'station', 'n' => 'Pflegepraktikum', 'min' => 120, 'g' => 'Funktions- und Versorgungsbereiche'], ['k' => 'aemp', 'n' => 'AEMP (Zentralsterilisation)', 'min' => 80, 'g' => 'Funktions- und Versorgungsbereiche'],
      ['k' => 'a_op', 'n' => 'Operationsdienst', 'min' => 140, 'g' => 'Funktions- und Versorgungsbereiche'], ['k' => 'a_schmerz', 'n' => 'Schmerzambulanz / Schmerzdienst', 'min' => 120, 'g' => 'Funktions- und Versorgungsbereiche'],
      ['k' => 'zna', 'n' => 'Notaufnahme und Ambulanz', 'min' => 200, 'g' => 'Funktions- und Versorgungsbereiche'], ['k' => 'endo', 'n' => 'Interventionelle Funktionseinheiten', 'min' => 160, 'g' => 'Funktions- und Versorgungsbereiche'],
      ['k' => 'frei', 'n' => 'Stunden zur freien Verteilung', 'min' => 80],
      ['k' => 'nacht', 'n' => 'Nachtdienst', 'min' => 80, 'max' => 120, 'noPa' => true]]],
  'pflege' => ['n' => 'Pflegefachfrau / Pflegefachmann (generalistisch)', 'short' => 'Pflege', 'law' => 'PflBG · PflAPrV (Anlage 7)', 'months' => 36, 'theory' => 2100, 'practice' => 2500, 'paPct' => 10,
    'paNote' => 'Mindestens 10 % der während eines Einsatzes zu leistenden Ausbildungszeit (§ 4 PflAPrV).', 'night' => [80, 120], 'testat' => false,
    'ksName' => 'Curriculare Einheit', 'ks' => ['CE 01', 'CE 02', 'CE 03', 'CE 04', 'CE 05', 'CE 06', 'CE 07', 'CE 08', 'CE 09', 'CE 10', 'CE 11'],
    'subjects' => ['Pflegeprozess & Pflegediagnostik', 'Kommunikation & Beratung', 'Akutpflege', 'Langzeitpflege', 'Ambulante Pflege', 'Pädiatrische Pflege', 'Psychiatrische Pflege', 'Anatomie & Physiologie', 'Krankheitslehre', 'Pharmakologie', 'Recht & Berufskunde', 'Pflegewissenschaft'],
    'exam' => 'Staatliche Prüfung mit Zwischenprüfung nach dem 2. Ausbildungsjahr.', 'notes' => ['Pädiatrie und Psychiatrie können auch außerhalb von Kinder- bzw. psychiatrischen Kliniken stattfinden (Landesregelungen beachten).', 'Vertiefungseinsatz beim Träger der praktischen Ausbildung im letzten Drittel.', 'Nachtdienst: 80–120 Std. ab der zweiten Ausbildungshälfte (§ 1 Abs. 6 PflAPrV).'],
    'areas' => [
      ['k' => 'orient', 'n' => 'Orientierungseinsatz', 'min' => 400, 'g' => '1./2. Ausbildungsdrittel'],
      ['k' => 'p_akut', 'n' => 'Stationäre Akutpflege', 'min' => 400, 'g' => '1./2. Ausbildungsdrittel'], ['k' => 'p_lang', 'n' => 'Stationäre Langzeitpflege', 'min' => 400, 'g' => '1./2. Ausbildungsdrittel'],
      ['k' => 'p_amb', 'n' => 'Ambulante Akut-/Langzeitpflege', 'min' => 400, 'g' => '1./2. Ausbildungsdrittel'], ['k' => 'p_paed', 'n' => 'Pädiatrische Versorgung', 'min' => 120, 'g' => '1./2. Ausbildungsdrittel'],
      ['k' => 'p_psych', 'n' => 'Psychiatrische Versorgung', 'min' => 120, 'g' => 'Letztes Ausbildungsdrittel'],
      ['k' => 'p_vert', 'n' => 'Vertiefungseinsatz', 'min' => 500, 'wp' => true, 'g' => 'Letztes Ausbildungsdrittel', 'choiceMode' => 'list', 'choices' => ['Stationäre Akutpflege', 'Stationäre Langzeitpflege', 'Ambulante Akut-/Langzeitpflege', 'Ambulante Langzeitpflege', 'Pädiatrische Versorgung', 'Psychiatrische Versorgung']],
      ['k' => 'p_weit', 'n' => 'Weiterer Einsatz', 'min' => 80, 'wp' => true, 'g' => 'Letztes Ausbildungsdrittel', 'choiceMode' => 'suggest', 'choices' => ['Pflegeberatung', 'Rehabilitation', 'Palliation', 'Hospiz', 'Intensivpflege', 'Notaufnahme']],
      ['k' => 'frei', 'n' => 'Stunden zur freien Verteilung', 'min' => 80, 'g' => 'Letztes Ausbildungsdrittel'],
      ['k' => 'nacht', 'n' => 'Nachtdienst', 'min' => 80, 'max' => 120, 'noPa' => true]]],
  'pfa' => ['n' => 'Pflegefachassistenz', 'short' => 'PFA', 'law' => 'PflFAssG · PflFAssAPrV (Anlage 3), ab 01.01.2027', 'months' => 18, 'theory' => 1050, 'practice' => 1280, 'paPct' => 10,
    'paNote' => 'Mindestens 10 % der während eines Einsatzes zu leistenden Ausbildungszeit (§ 5 PflFAssAPrV).', 'night' => null, 'testat' => false,
    'ksName' => 'Curriculare Einheit', 'ks' => ['CE 1', 'CE 2', 'CE 3', 'CE 4', 'CE 5', 'CE 6', 'CE 7', 'CE 8', 'CE 9'],
    'subjects' => ['Grundlagen der Pflege', 'Körperpflege & Mobilität', 'Ernährung & Ausscheidung', 'Kommunikation', 'Hygiene', 'Medikamente & Vitalzeichen', 'Recht & Berufskunde'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil.', 'notes' => ['Bis 31.12.2032 kann einer der Einsätze Akut- oder ambulante Pflege um bis zu 120 Std. gekürzt werden; die Stunden gehen in die freie Verteilung.', 'Verkürzung bei beruflicher Vorerfahrung möglich.'],
    'areas' => [
      ['k' => 'f_akut', 'n' => 'Akutpflege in stationären Einrichtungen', 'min' => 240], ['k' => 'f_lang', 'n' => 'Langzeitpflege in stationären Einrichtungen', 'min' => 240],
      ['k' => 'f_amb', 'n' => 'Ambulante Akut- und Langzeitpflege', 'min' => 240],
      ['k' => 'f_traeger', 'n' => 'Verlängerung beim Träger der praktischen Ausbildung', 'min' => 440, 'wp' => true, 'choiceMode' => 'list', 'choices' => ['Akutpflege in stationären Einrichtungen', 'Langzeitpflege in stationären Einrichtungen', 'Ambulante Akut- und Langzeitpflege']],
      ['k' => 'frei', 'n' => 'Stunden zur freien Verteilung', 'min' => 120]]],
  'notsan' => ['n' => 'Notfallsanitäterin / Notfallsanitäter', 'short' => 'NotSan', 'law' => 'NotSanG · NotSan-APrV (Anlage 2 und 3)', 'months' => 36, 'theory' => 1920, 'practice' => 2680, 'paPct' => 0,
    'paNote' => 'Kein fester Prozentsatz – angemessenes Verhältnis von Auszubildenden zu Praxisanleitenden (§ 3 NotSan-APrV). Wert bei Bedarf anpassen.', 'night' => null, 'testat' => false,
    'ksName' => 'Themenbereich', 'ks' => ['TB 1', 'TB 2', 'TB 3', 'TB 4', 'TB 5', 'TB 6', 'TB 7', 'TB 8', 'TB 9', 'TB 10'],
    'subjects' => ['Notfallmedizin', 'Anatomie & Physiologie', 'Pharmakologie', 'Einsatztaktik & Organisation', 'Medizintechnik', 'Recht & Berufskunde', 'Kommunikation & Psychosoziales', 'Hygiene'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil (Fallbeispiele).', 'notes' => ['Lehrrettungswache 1.960 Std., geeignete Krankenhäuser 720 Std.', 'Anästhesie/OP und Intensiv können teilweise durch simulatorgestütztes Training ersetzt werden.'],
    'areas' => [
      ['k' => 'n_wache', 'n' => 'Dienst auf der Rettungswache', 'min' => 40, 'g' => 'Lehrrettungswache'], ['k' => 'n_einsatz', 'n' => 'Notfalleinsätze durchführen und organisieren', 'min' => 1600, 'g' => 'Lehrrettungswache'],
      ['k' => 'n_frei', 'n' => 'Freie Verteilung / Leitstelle', 'min' => 320, 'g' => 'Lehrrettungswache'],
      ['k' => 'n_pflege', 'n' => 'Pflegeabteilung', 'min' => 80, 'g' => 'Krankenhaus'], ['k' => 'n_zna', 'n' => 'Interdisziplinäre Notfallaufnahme', 'min' => 120, 'g' => 'Krankenhaus'],
      ['k' => 'n_anae', 'n' => 'Anästhesie- und OP-Abteilung', 'min' => 280, 'g' => 'Krankenhaus'], ['k' => 'n_its', 'n' => 'Intensivmedizinische Abteilung', 'min' => 120, 'g' => 'Krankenhaus'],
      ['k' => 'n_paed', 'n' => 'Geburtshilfe / Pädiatrie / Kinderchirurgie', 'min' => 40, 'g' => 'Krankenhaus'], ['k' => 'n_psych', 'n' => 'Psychiatrie / Gerontopsychiatrie / Geriatrie', 'min' => 80, 'g' => 'Krankenhaus']]],
  'mtr' => ['n' => 'Medizinische Technologie für Radiologie', 'short' => 'MTR', 'law' => 'MTBG · MTAPrV (Anlage 6 Teil B)', 'months' => 36, 'theory' => 2600, 'practice' => 2000, 'paPct' => 15,
    'paNote' => 'Mindestens 15 % (Länder können bis 31.12.2030 auf bis zu 10 % absenken, § 19 MTBG).', 'night' => null, 'testat' => false,
    'ksName' => 'Kompetenzbereich', 'ks' => ['KB I', 'KB II', 'KB III', 'KB IV', 'KB V'],
    'subjects' => ['Radiologie', 'Strahlentherapie', 'Nuklearmedizin', 'Strahlenschutz & Physik', 'Anatomie & Physiologie', 'Fallbearbeitung', 'Recht & Berufskunde'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil (Radiologie, Strahlentherapie, Nuklearmedizin).', 'notes' => ['Orientierungseinsatz innerhalb der Probezeit beim Träger der praktischen Ausbildung.', 'Interprofessionelles Praktikum: 160 Std., davon mindestens 80 Std. in der Pflege.'],
    'areas' => [
      ['k' => 'orient', 'n' => 'Orientierungseinsatz (Probezeit)', 'min' => 120], ['k' => 'r_rad', 'n' => 'Radiologie', 'min' => 700], ['k' => 'r_strahl', 'n' => 'Strahlentherapie', 'min' => 400],
      ['k' => 'r_nuk', 'n' => 'Nuklearmedizin', 'min' => 300], ['k' => 'ipp', 'n' => 'Interprofessionelles Praktikum', 'min' => 160], ['k' => 'frei', 'n' => 'Stunden zur freien Verteilung', 'min' => 320]]],
  'mtl' => ['n' => 'Medizinische Technologie für Laboratoriumsanalytik', 'short' => 'MTL', 'law' => 'MTBG · MTAPrV (Anlage 6 Teil A)', 'months' => 36, 'theory' => 2600, 'practice' => 2000, 'paPct' => 15,
    'paNote' => 'Mindestens 15 % (Länder können bis 31.12.2030 auf bis zu 10 % absenken, § 19 MTBG).', 'night' => null, 'testat' => false,
    'ksName' => 'Kompetenzbereich', 'ks' => ['KB I', 'KB II', 'KB III', 'KB IV'],
    'subjects' => ['Hämatologie & Hämostaseologie', 'Medizinische Chemie', 'Immunologie & Transfusionsmedizin', 'Infektionsanalytik / Mikrobiologie', 'Histologie & Zytologie', 'Molekulargenetik', 'Qualitätsmanagement', 'Recht & Berufskunde'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil.', 'notes' => ['Orientierungseinsatz innerhalb der Probezeit beim Träger der praktischen Ausbildung.'],
    'areas' => [
      ['k' => 'orient', 'n' => 'Orientierungseinsatz (Probezeit)', 'min' => 120], ['k' => 'l_ana', 'n' => 'Analyseprozess (Hämatologie, Chemie, Immunologie, Infektionsanalytik …)', 'min' => 1000],
      ['k' => 'l_prep', 'n' => 'Präparateaufbereitung (Histologie, Zytologie)', 'min' => 300], ['k' => 'l_qm', 'n' => 'Qualitäts-, Risiko-, Prozess- und Datenmanagement', 'min' => 160],
      ['k' => 'ipp', 'n' => 'Interprofessionelles Praktikum', 'min' => 120], ['k' => 'frei', 'n' => 'Stunden zur freien Verteilung', 'min' => 300]]],
  'mtf' => ['n' => 'Medizinische Technologie für Funktionsdiagnostik', 'short' => 'MTF', 'law' => 'MTBG · MTAPrV (Anlage 6 Teil C)', 'months' => 36, 'theory' => 2400, 'practice' => 2200, 'paPct' => 15,
    'paNote' => 'Mindestens 15 % (Länder können bis 31.12.2030 auf bis zu 10 % absenken, § 19 MTBG).', 'night' => null, 'testat' => false,
    'ksName' => 'Kompetenzbereich', 'ks' => ['KB I', 'KB II', 'KB III', 'KB IV'],
    'subjects' => ['Neurophysiologie', 'Kardiologie', 'Angiologie', 'Pneumologie', 'Audiologie & HNO', 'Anatomie & Physiologie', 'Recht & Berufskunde'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil.', 'notes' => ['Interprofessionelles Praktikum: 160 Std., davon mindestens 80 Std. in der Pflege.'],
    'areas' => [
      ['k' => 'orient', 'n' => 'Orientierungseinsatz (Probezeit)', 'min' => 120], ['k' => 'f_sinn', 'n' => 'Sinnesorgane (Hören, Gleichgewicht, Riechen, Schmecken)', 'min' => 480],
      ['k' => 'f_neuro', 'n' => 'Nervensystem und Muskelfunktion', 'min' => 480], ['k' => 'f_herz', 'n' => 'Herz-Kreislauf', 'min' => 280], ['k' => 'f_gef', 'n' => 'Gefäßsystem', 'min' => 180],
      ['k' => 'f_resp', 'n' => 'Respiratorisches System', 'min' => 280], ['k' => 'ipp', 'n' => 'Interprofessionelles Praktikum', 'min' => 160], ['k' => 'frei', 'n' => 'Stunden zur freien Verteilung', 'min' => 220]]],
  'physio' => ['n' => 'Physiotherapie', 'short' => 'PT', 'law' => 'MPhG · PhysTh-APrV (Anlage 1)', 'months' => 36, 'theory' => 2900, 'practice' => 1600, 'paPct' => 0,
    'paNote' => 'Keine bundesrechtliche Prozentvorgabe – Wert bei Bedarf nach Landesrecht/Schulkonzept setzen.', 'night' => null, 'testat' => false,
    'ksName' => 'Fachbereich', 'ks' => ['Grundlagen', 'Befund & Methodik', 'Fachgebiete', 'Prävention & Sport'],
    'subjects' => ['Anatomie', 'Physiologie', 'Krankheitslehre', 'Krankengymnastische Behandlungstechniken', 'Bewegungserziehung', 'Massagetherapie', 'Elektro-, Licht-, Strahlentherapie', 'Hydro-, Balneo-, Thermotherapie', 'Methodische Anwendung', 'Berufs-, Gesetzes- und Staatskunde'],
    'exam' => 'Staatliche Prüfung: schriftlicher, mündlicher und praktischer Teil.', 'notes' => ['240 Std. zur Verteilung auf die Fachgebiete; 80 Std. in sonstigen Einrichtungen / Exkursionen.'],
    'areas' => [
      ['k' => 'ph_chir', 'n' => 'Chirurgie', 'min' => 240], ['k' => 'ph_inn', 'n' => 'Innere Medizin', 'min' => 240], ['k' => 'ph_ortho', 'n' => 'Orthopädie', 'min' => 240],
      ['k' => 'ph_neuro', 'n' => 'Neurologie', 'min' => 240], ['k' => 'ph_paed', 'n' => 'Pädiatrie', 'min' => 160], ['k' => 'ph_psych', 'n' => 'Psychiatrie', 'min' => 80],
      ['k' => 'ph_gyn', 'n' => 'Gynäkologie', 'min' => 80], ['k' => 'frei', 'n' => 'Zur Verteilung auf die Fachgebiete', 'min' => 240], ['k' => 'ph_sonst', 'n' => 'Sonstige Einrichtungen / Exkursionen', 'min' => 80]]],
];
function program_defs(): array {
  $d = PROGRAMS; $cu = get_setting('custom_programs', []);
  if (is_array($cu)) foreach ($cu as $k => $p) if (is_array($p) && !isset($d[$k])) $d[$k] = $p + ['custom' => true];
  return $d;
}
function program_exists(string $k): bool { return $k !== '' && isset(program_defs()[$k]); }
function programs(bool $fresh = false): array {
  static $cache = null; if ($cache !== null && !$fresh) return $cache;
  $cfg = get_setting('program_cfg', []); $defs = program_defs(); $out = [];
  $order = get_setting('program_order', []); $keys = array_values(array_unique(array_merge(array_filter(is_array($order) ? $order : [], function ($k) use ($defs) { return isset($defs[$k]); }), array_keys($defs))));
  foreach ($keys as $k) {
    if ($k !== 'ota' && pm()) continue; /* Persönliche Übersicht: nur OTA */
    $p = $defs[$k]; $c = is_array($cfg[$k] ?? null) ? $cfg[$k] : [];
    $p['k'] = $k; $p += ['areas' => [], 'notes' => [], 'ks' => [], 'subjects' => [], 'night' => null, 'testat' => false, 'paPct' => 10, 'months' => 36, 'theory' => 0, 'practice' => 0, 'law' => '', 'paNote' => '', 'exam' => '', 'ksName' => 'Kompetenzschwerpunkt'];
    if (is_array($c['def'] ?? null)) foreach (PROG_FIELDS as $f) if (array_key_exists($f, $c['def'])) $p[$f] = $c['def'][$f];
    if (is_array($c['areaList'] ?? null)) $p['areas'] = $c['areaList'];
    elseif ($k === 'ota') { $p['areas'] = practice_areas(); foreach ($p['areas'] as &$a) if ($a['k'] === 'wp1' || $a['k'] === 'wp2') $a += ['wp' => true, 'choices' => OTA_WP, 'choiceMode' => 'suggest', 'noRepeat' => true, 'g' => 'Wahlpflicht']; unset($a); }
    else { foreach ($p['areas'] as &$a) { $o = $c['areas'][$a['k']] ?? null; if (is_array($o)) { $a['min'] = (int)($o['min'] ?? $a['min']); if (!empty($o['max'])) $a['max'] = (int)$o['max']; else if (isset($o['max'])) unset($a['max']); } } unset($a); }
    if (isset($c['paPct'])) $p['paPct'] = (float)$c['paPct']; elseif ($k === 'ota') $p['paPct'] = (float)get_setting('pa_pct', 10);
    if (isset($c['theory'])) $p['theory'] = (int)$c['theory'];
    if (isset($c['ks']) && is_array($c['ks']) && $c['ks']) $p['ks'] = array_values(array_map('strval', $c['ks']));
    if (isset($c['subjects']) && is_array($c['subjects']) && $c['subjects']) $p['subjects'] = array_values(array_map('strval', $c['subjects']));
    $p['active'] = $k === 'ota' ? true : (bool)($c['active'] ?? true);
    $p['custom'] = !empty($p['custom']); $p['edited'] = !empty($c['def']) || isset($c['areaList']);
    $out[] = $p;
  }
  return $cache = $out;
}
function program_area_clean(array $list, string $pk): array {
  if (count($list) > 60) fail('Höchstens 60 Einsätze je Ausbildungsgang.');
  $out = []; $seen = [];
  foreach ($list as $i => $a) {
    if (!is_array($a)) continue;
    $k = (string)($a['k'] ?? ''); if (!preg_match('/^[a-z0-9_]{1,20}$/', $k) || isset($seen[$k])) { do { $k = 'x' . bin2hex(random_bytes(3)); } while (isset($seen[$k])); }
    $n = cut(trim((string)($a['n'] ?? '')), 120); if ($n === '') fail('Einsatz ' . ($i + 1) . ': Bitte einen Namen angeben.');
    $mn = (int)($a['min'] ?? 0); $mx = (int)($a['max'] ?? 0);
    if ($mn < 0 || $mn > 5000 || $mx < 0 || $mx > 5000) fail($n . ': Ungültige Stundenzahl.'); if ($mx && $mx < $mn) fail($n . ': Das Maximum darf nicht kleiner als das Minimum sein.');
    $o = ['k' => $k, 'n' => $n, 'min' => $mn]; if ($mx) $o['max'] = $mx;
    $g = cut(trim((string)($a['g'] ?? '')), 60); if ($g !== '') $o['g'] = $g;
    if (!empty($a['opt'])) $o['opt'] = true; if (!empty($a['noPa'])) $o['noPa'] = true;
    if (!empty($a['wp'])) {
      $o['wp'] = true;
      $ch = array_values(array_unique(array_filter(array_map(function ($x) { return cut(trim((string)$x), 80); }, is_array($a['choices'] ?? null) ? $a['choices'] : []), 'strlen')));
      if (count($ch) > 60) fail($n . ': Höchstens 60 Auswahlmöglichkeiten.'); if ($ch) $o['choices'] = $ch;
      $m = (string)($a['choiceMode'] ?? 'suggest'); $o['choiceMode'] = in_array($m, ['free', 'suggest', 'list'], true) ? $m : 'suggest';
      if ($o['choiceMode'] === 'list' && !$ch) fail($n . ': Für „nur aus der Liste“ bitte mindestens eine Auswahl angeben.');
      if (!empty($a['noRepeat'])) $o['noRepeat'] = true;
    }
    $seen[$k] = 1; $out[] = $o;
  }
  if (!$out) fail('Bitte mindestens einen Einsatz anlegen.');
  return $out;
}
function facility_find_or_create(string $name, array $u): string {
  $name = cut(trim($name), 120); if ($name === '') return '';
  $f = q1("SELECT id FROM records WHERE kind = 'facility' AND lower(json_extract(data, '$.name')) = lower(?)", [$name]); if ($f) return $f['id'];
  $fid = nid(); q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'facility', NULL, ?, ?, ?, ?)", [$fid, json_encode(['name' => $name, 'type' => 'intern', 'address' => '', 'phone' => '', 'email' => '', 'capacity' => 0, 'areas' => [], 'note' => 'Anstellungsträger (aus Datenübernahme)', 'contacts' => []], JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]);
  return $fid;
}
function program_students(string $pk): array { $r = []; foreach (qcol("SELECT id FROM users WHERE role = 'schueler'") as $sid) if (program_of_student($sid)['k'] === $pk) $r[] = $sid; return $r; }
function program(string $k): array { foreach (programs() as $p) if ($p['k'] === $k) return $p; return programs()[0]; }
function team_programs(): array { $m = get_setting('team_programs', []); return is_array($m) ? $m : []; }
function default_program(): string { $d = (string)get_setting('default_program', 'ota'); return program_exists($d) ? $d : 'ota'; }
function program_of_student(string $sid): array {
  $tp = team_programs();
  foreach (qcol("SELECT t.id FROM team_members tm JOIN teams t ON t.id = tm.team_id WHERE tm.user_id = ? AND (t.parent_id IS NULL OR t.parent_id = '') ORDER BY t.name", [$sid]) as $tid)
    if (!empty($tp[$tid]) && program_exists($tp[$tid])) return program($tp[$tid]);
  return program(default_program());
}
function program_from_text(string $t): string {
  $s = mb_strtolower(trim($t)); if ($s === '') return '';
  if (program_exists($s)) return $s;
  foreach (programs() as $p) if (mb_strtolower($p['short']) === $s || mb_strtolower($p['n']) === $s) return $p['k'];
  $rules = ['/\bota\b|operationstechn/' => 'ota', '/\bata\b|anästhesietechn|anaesthesietechn/' => 'ata', '/assistenz.*pflege|pflegefachassist|\bpfa\b|pflegehelf/' => 'pfa',
    '/notfallsan|notsan|rettung/' => 'notsan', '/\bmtr\b|radiolog/' => 'mtr', '/\bmtl\b|labor/' => 'mtl', '/\bmtf\b|funktionsdiag/' => 'mtf', '/physio|\bpt\b/' => 'physio', '/pflege/' => 'pflege'];
  foreach ($rules as $re => $k) if (preg_match($re . 'u', $s)) return $k;
  return '';
}

/* Azubi-Ordner: Schüler*innen nur eigener; Lehrkräfte mit Noten-Recht alle; Entwicklung nie */
function folder_read(array $u, string $sid): string {
  if ($u['role'] === 'schueler') return $u['id'];
  if (is_dev($u)) fail('Der Azubi-Ordner ist für Entwickler-Konten ausgeblendet.', 403);
  return student_or_fail($sid)['id'];
}
function folder_write(array $u, string $sid): string {
  if ($u['role'] === 'schueler') return $u['id'];
  if (!can($u, 'grades_edit')) fail('Dafür fehlt dir die Berechtigung.', 403);
  return student_or_fail($sid)['id'];
}
const APP_VERSION = '56';
/* ---------- Stammdaten & Planung: einheitliche, geprüfte Datensätze ---------- */
const REC = [
  'room'       => ['w' => 'curriculum_edit', 'r' => 'all', 'f' => ['name' => 's80!', 'kind' => 's20', 'capacity' => 'i', 'note' => 's300']],
  'unavail'    => ['w' => 'timetable_edit', 'r' => 'staff', 'f' => ['teacherId' => 'u!', 'from' => 'd!', 'to' => 'd!', 'note' => 's200']],
  'curriculum' => ['w' => 'curriculum_edit', 'r' => 'all', 'f' => ['name' => 's120!', 'description' => 's1000', 'teamIds' => 'ids', 'type' => 's10', 'program' => 's12', 'source' => 's200']],
  'cunit'      => ['w' => 'curriculum_edit', 'r' => 'all', 'f' => ['curriculumId' => 'rc!', 'parentId' => 's32', 'code' => 's20', 'title' => 's160!', 'hours' => 'n', 'ks' => 'i', 'kind' => 's20', 'sort' => 'i', 'description' => 's1000', 'hj' => 'list', 'area' => 's20', 'choice' => 's100']],
  'facility'   => ['w' => 'placements_edit', 'r' => 'all', 'f' => ['name' => 's120!', 'type' => 's20', 'address' => 's200', 'phone' => 's40', 'email' => 's120', 'opName' => 's80', 'opPhone' => 's40', 'opEmail' => 's120', 'capacity' => 'i', 'areas' => 'list', 'note' => 's1000', 'contacts' => 'json']],
  'placement'  => ['w' => 'placements_edit', 'r' => 'own', 'f' => ['studentId' => 'st!', 'facilityId' => 'rf!', 'area' => 's20', 'from' => 'd!', 'to' => 'd!', 'status' => 's20', 'note' => 's300', 'wpChoice' => 's100', 'src' => 's20', 'extId' => 's80', 'edited' => 'b']],
  'epblock'    => ['w' => 'placements_edit', 'r' => 'own', 'f' => ['type' => 's20!', 'studentId' => 's32', 'teamId' => 's32', 'from' => 'd!', 'to' => 'd!', 'note' => 's200']],
  'paplan'     => ['w' => 'placements_edit|own', 'r' => 'own', 'f' => ['studentId' => 'st!', 'date' => 'd!', 'time' => 's5', 'hours' => 'n', 'title' => 's120!', 'instructor' => 's80', 'area' => 's20', 'status' => 's20', 'note' => 's300']],
  'applicant'  => ['w' => 'applicants_manage', 'r' => 'applicants_manage', 'f' => ['name' => 's120!', 'email' => 's120', 'phone' => 's40', 'birthdate' => 'd', 'address' => 's200', 'teamId' => 's32', 'status' => 's20', 'source' => 's60', 'rating' => 'i', 'interview' => 's20', 'notes' => 's4000', 'studentId' => 's32']],
  'instrument' => ['w' => 'placements_edit', 'r' => 'all', 'f' => ['name' => 's120!', 'aka' => 's200', 'cat' => 's20', 'pic' => 's40', 'areas' => 'list', 'descr' => 's4000', 'use' => 's2000', 'tips' => 's2000', 'author' => 's32']],
  'hkitem'     => ['w' => 'placements_edit', 'r' => 'all', 'f' => ['facilityId' => 'rf!', 'type' => 's20', 'name' => 's120!', 'note' => 's500', 'author' => 's32']],
  'richtkarte' => ['w' => 'placements_edit', 'r' => 'all', 'f' => ['facilityId' => 'rf!', 'area' => 's20', 'title' => 's160!', 'surgeon' => 's120', 'positioning' => 's1500', 'notes' => 's4000', 'items' => 'json', 'author' => 's32', 'editor' => 's32']],
  'opstd'      => ['w' => 'placements_edit', 'r' => 'all', 'f' => ['facilityId' => 'rf!', 'area' => 's20', 'type' => 's20', 'title' => 's160!', 'text' => 's6000', 'author' => 's32']],
  'template'   => ['w' => 'reports_edit', 'r' => 'staff', 'f' => ['name' => 's120!', 'kind' => 's20', 'paper' => 's10', 'blocks' => 'json', 'subject' => 's200', 'body' => 's20000']],
  'commlog'    => ['w' => '', 'r' => 'comm_send', 'f' => []],
];
function rec_can(array $u, string $kind, string $mode, ?array $data = null): bool {
  $def = REC[$kind] ?? null; if (!$def) return false; $rule = $def[$mode];
  if (in_array($kind, COLLAB_KINDS, true) && $mode === 'w' && $u['role'] === 'schueler') return true; /* gemeinsam gepflegt */
  if (in_array($kind, AUTHOR_KINDS, true) && $mode === 'w' && $u['role'] === 'schueler') return $data !== null && ($data['author'] ?? '') === $u['id'];
  if ($mode === 'w' && $u['role'] === 'schueler' && pm()) { if ($kind === 'facility') return true; if (in_array($kind, ['placement', 'epblock', 'paplan'], true) && $data !== null && ($data['studentId'] ?? '') === $u['id'] && ($data['teamId'] ?? '') === '') return true; }
  if ($rule === '') return false;
  if ($rule === 'all') return true;
  if ($rule === 'staff') return $u['role'] !== 'schueler';
  foreach (explode('|', $rule) as $r) {
    if ($r === 'own') { if ($u['role'] === 'schueler' && $data !== null && ($data['studentId'] ?? '') === $u['id']) return true; if ($u['role'] !== 'schueler' && $mode === 'r') return !is_dev($u) || $kind !== 'paplan'; continue; }
    if (can($u, $r)) return true;
  }
  return false;
}
function rec_clean(string $kind, array $in): array {
  $out = [];
  foreach (REC[$kind]['f'] as $k => $t) {
    $req = substr($t, -1) === '!'; $t = rtrim($t, '!'); $v = $in[$k] ?? null;
    if ($t[0] === 's' && is_numeric(substr($t, 1))) { $v = cut(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)($v ?? '')) ?? ''), (int)substr($t, 1)); if ($req && $v === '') fail('Bitte alle Pflichtfelder ausfüllen.'); }
    elseif ($t === 'i') { $v = (int)($v ?? 0); }
    elseif ($t === 'b') { $v = !empty($v); }
    elseif ($t === 'n') { $v = round((float)str_replace(',', '.', (string)($v ?? 0)), 2); }
    elseif ($t === 'd') { $v = (string)($v ?? ''); if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) fail('Ungültiges Datum.'); if ($req && $v === '') fail('Bitte ein Datum angeben.'); }
    elseif ($t === 'u') { $v = (string)($v ?? ''); if (!q1("SELECT 1 FROM users WHERE id = ? AND role <> 'schueler'", [$v])) fail('Bitte eine Lehrkraft wählen.'); }
    elseif ($t === 'st') { $v = (string)($v ?? ''); student_or_fail($v); }
    elseif ($t === 'rc' || $t === 'rf') { $v = (string)($v ?? ''); if (!q1('SELECT 1 FROM records WHERE id = ? AND kind = ?', [$v, $t === 'rc' ? 'curriculum' : 'facility'])) fail('Bezug nicht gefunden.'); }
    elseif ($t === 'ids' || $t === 'list') { $v = array_values(array_slice(array_filter(array_map(function ($x) { return cut((string)$x, 100); }, is_array($v) ? $v : []), 'strlen'), 0, 300)); }
    elseif ($t === 'json') { $v = is_array($v) ? $v : []; if (strlen(json_encode($v)) > 120000) fail('Zu viele Angaben.'); }
    $out[$k] = $v;
  }
  if (isset($out['from'], $out['to']) && $out['from'] !== '' && $out['to'] !== '' && $out['to'] < $out['from']) fail('„Bis“ darf nicht vor „Von“ liegen.');
  return $out;
}
function rec_row(array $r): array { $d = json_decode($r['data'], true) ?: []; unset($d['id'], $d['created'], $d['updated'], $d['by']); return ['id' => $r['id'], 'created' => $r['created'], 'updated' => $r['updated'], 'by' => $r['by_id']] + $d; }
function records_for(array $u): array {
  $o = [];
  foreach (array_keys(REC) as $k) {
    if ($u['role'] === 'schueler' && $k === 'epblock') { $o[$k] = array_map('rec_row', qa("SELECT * FROM records WHERE kind = 'epblock' AND (owner = ? OR json_extract(data, '$.teamId') IN (SELECT team_id FROM team_members WHERE user_id = ?)) ORDER BY created", [$u['id'], $u['id']])); continue; }
    if ($u['role'] === 'schueler' && REC[$k]['r'] === 'own') { $o[$k] = array_map('rec_row', qa('SELECT * FROM records WHERE kind = ? AND owner = ? ORDER BY created', [$k, $u['id']])); continue; }
    $o[$k] = rec_can($u, $k, 'r') ? array_map('rec_row', qa('SELECT * FROM records WHERE kind = ? ORDER BY created', [$k])) : [];
  }
  if ($u['role'] === 'schueler' && !pm()) $o['facility'] = array_map(function ($f) { return ['id' => $f['id'], 'name' => $f['name'], 'address' => $f['address'] ?? '', 'type' => $f['type'] ?? '']; }, $o['facility']);
  return $o;
}
function rfile_owner_ok(array $u, string $ok, string $oid, bool $write): void {
  if ($ok === 'student') { if ($u['role'] === 'schueler') { if ($write || $oid !== $u['id']) fail('Dafür fehlt dir die Berechtigung.', 403); return; } if (!can($u, 'files_manage')) fail('Dafür fehlt dir die Berechtigung.', 403); student_or_fail($oid); return; }
  if ($ok === 'book') { if ($oid !== 'all') fail('Ungültig.'); if ($write && !books_admin($u)) fail('Dafür fehlt dir die Berechtigung „Anatomie-Bücher verwalten“.', 403); return; }
  if ($ok === 'bookcover') { if (!q1("SELECT 1 FROM rfiles WHERE id = ? AND owner_kind = 'book'", [$oid])) fail('Buch nicht gefunden.', 404); if ($write && !books_admin($u)) fail('Dafür fehlt dir die Berechtigung „Anatomie-Bücher verwalten“.', 403); return; }
  if ($ok === 'print') { if ($oid !== 'all') fail('Ungültig.'); if ($write && !is_super($u)) fail('Nur die Verwaltung kann Unterlagen im Print-Center bereitstellen.', 403); return; }
  if (in_array($ok, AUTHOR_KINDS, true)) { $r = q1('SELECT * FROM records WHERE id = ? AND kind = ?', [$oid, $ok]); if (!$r) fail('Eintrag nicht gefunden.', 404);
    if ($write && $ok !== 'instrument' && !is_super($u) && !can($u, 'placements_edit') && ((json_decode($r['data'], true) ?: [])['author'] ?? '') !== $u['id']) fail('Bilder kann nur die Person ändern, die den Eintrag erstellt hat.', 403); return; }
  if ($ok === 'applicant') { if (!can($u, 'applicants_manage')) fail('Dafür fehlt dir die Berechtigung.', 403); if (!q1("SELECT 1 FROM records WHERE id = ? AND kind = 'applicant'", [$oid])) fail('Bewerbung nicht gefunden.', 404); return; }
  fail('Ungültig.');
}
function fill_tpl(string $t, array $vars): string { return preg_replace_callback('/\{\{\s*([a-zäöüß_]+)\s*\}\}/iu', function ($m) use ($vars) { return $vars[mb_strtolower($m[1])] ?? $m[0]; }, $t); }
function workdays_php(string $from, string $to): int { $n = 0; $d = strtotime($from); $e = strtotime($to); if ($d === false || $e === false) return 0;
  for ($i = 0; $d <= $e && $i < 3700; $d = strtotime('+1 day', $d), $i++) { $w = (int)date('N', $d); if ($w < 6) $n++; } return $n; }
function abs_hours(array $in, string $from, string $to, bool $required): float {
  $raw = $in['hours'] ?? null;
  if ($raw === null || $raw === '') { if ($required) fail('Bitte die Fehlstunden angeben.'); return (float)(workdays_php($from, $to) * 8); }
  $h = round((float)str_replace(',', '.', (string)$raw), 2);
  if ($h <= 0 || $h > 2000) fail('Die Fehlstunden müssen größer als 0 sein.');
  return $h;
}
const SIG_ROLES = ['Praxisanleiter:in', 'OP-Leitung', 'Praxisbegleiter:in', 'Beurteiler:in'];
function folder_meta(array $r): array { $m = json_decode((string)($r['folder_meta'] ?? '{}'), true); return is_array($m) ? $m : []; }
function area_label(string $k, array $meta, string $sid = ''): string {
  $a = area_def($k, $sid); if (!$a) return $k; $n = $a['n']; if (!empty($a['wp']) && !empty($meta[$k])) $n .= ' – ' . $meta[$k]; return $n;
}
function sig_row(array $r): array { return ['id' => $r['id'], 'studentId' => $r['student_id'], 'kind' => $r['kind'], 'targets' => json_decode($r['targets'], true) ?: [], 'part' => (int)$r['part'],
  'summary' => json_decode($r['summary'], true) ?: (object)[], 'mode' => $r['mode'], 'expires' => (int)$r['expires'], 'status' => ($r['status'] === 'offen' && (int)$r['expires'] < time()) ? 'abgelaufen' : $r['status'],
  'signer' => $r['signer_name'], 'role' => $r['signer_role'], 'signedAt' => $r['signed_at'], 'created' => $r['created']]; }
function sig_throttle(): void {
  $n = (int)q1("SELECT COUNT(*) c FROM login_attempts WHERE username = '#sig' AND ip = ? AND at > ?", [client_ip(), time() - 600])['c'];
  if ($n > 80) fail('Zu viele Anfragen. Bitte in einigen Minuten erneut versuchen.', 429);
  q("INSERT INTO login_attempts (username, ip, at) VALUES ('#sig', ?, ?)", [client_ip(), time()]);
}
function sig_by_token(string $t): array {
  if (!preg_match('/^[a-f0-9]{32}$/', $t)) fail('Dieser Unterschriften-Link ist ungültig.', 404);
  $r = q1('SELECT * FROM signatures WHERE token_hash = ?', [hash('sha256', $t)]);
  if (!$r) fail('Dieser Unterschriften-Link ist ungültig oder wurde zurückgezogen.', 404);
  return $r;
}
const SHIFTS = ['', 'frueh', 'spaet', 'nacht', 'tag', 'bereitschaft', 'wochenende'];
function hours_vals(array $in): array {
  $area = s($in, 'area', 20); if (!area_ok($area)) fail('Bitte ein Fachgebiet wählen.');
  $h = (float)($in['hours'] ?? 8);
  if ($h <= 0 || $h > 24) fail('Die Stunden pro Tag müssen zwischen 0,5 und 24 liegen.');
  $sh = s($in, 'shift', 20); if (!in_array($sh, SHIFTS, true)) fail('Unbekannte Schicht.');
  return [$area, round($h, 2), s($in, 'signer', 80), $sh, s($in, 'note', 300)];
}
function pa_row(array $r): array { return ['id' => $r['id'], 'studentId' => $r['student_id'], 'date' => $r['date'], 'area' => $r['area'], 'hours' => (float)$r['hours'], 'title' => $r['title'], 'descr' => $r['descr'], 'signer' => $r['signer'], 'sigId' => $r['sig_id'] ?? null, 'verifiedBy' => $r['verified_by'], 'verifiedAt' => $r['verified_at']]; }
function event_can_edit(array $u, array $e): bool {
  if ($e['scope'] === 'private') return $e['created_by'] === $u['id'];
  if ($e['created_by'] === $u['id'] && $u['role'] !== 'schueler') return true;
  if ($e['scope'] === 'all') return is_super($u);
  return $e['team_id'] ? can_manage_team($u, team_or_fail($e['team_id'])) : false;
}
function hhmm(array $in, string $k): string { $v = s($in, $k, 5); if ($v !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) fail('Ungültige Uhrzeit.'); return $v; }
function color_in(array $in, string $k): string { $c = s($in, $k, 7); if ($c !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $c)) fail('Ungültige Farbe.'); return $c; }
/* v53: einfacher PDF-Textleser (ohne Zusatzprogramme) – für hochgeladene Einsatzpläne.
   Liest Text-Operatoren (Tj/TJ/'/") aus (Flate-)Content-Streams; eingescannte PDFs (nur Bilder) enthalten keinen Text. */
function pdf_unescape(string $s): string {
  $out = ''; $n = strlen($s);
  for ($i = 0; $i < $n; $i++) { $c = $s[$i]; if ($c !== '\\') { $out .= $c; continue; } $i++; if ($i >= $n) break; $d = $s[$i];
    if ($d === 'n') $out .= "\n"; elseif ($d === 'r') $out .= "\r"; elseif ($d === 't') $out .= "\t"; elseif ($d === 'b' || $d === 'f') {} elseif ($d === "\r" || $d === "\n") { if ($d === "\r" && ($s[$i + 1] ?? '') === "\n") $i++; }
    elseif (ctype_digit($d)) { $o = $d; for ($k = 0; $k < 2 && $i + 1 < $n && ctype_digit($s[$i + 1]); $k++) $o .= $s[++$i]; $out .= chr(octdec($o) & 255); } else $out .= $d; }
  return $out;
}
const PDF_HELV = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
function pdf_str(string $raw, bool $hex, ?array $f = null): array {   // [Text, Breite in 1/1000 em]
  if ($hex) { $h = preg_replace('/[^0-9a-f]/i', '', $raw); if (strlen($h) % 2) $h .= '0'; $b = hex2bin($h) ?: ''; } else $b = pdf_unescape($raw);
  $w = $f ? $f['b'] : 1; $o = ''; $wd = 0; $cm = $f['cm'] ?? null;
  if (!$cm && $w === 1 && strncmp($b, "\xFE\xFF", 2) === 0) { $t = mb_convert_encoding(substr($b, 2), 'UTF-8', 'UTF-16BE'); return [$t, mb_strlen($t) * 500]; }
  for ($i = 0; $i + $w <= strlen($b); $i += $w) {
    $c = $w === 2 ? (ord($b[$i]) << 8) | ord($b[$i + 1]) : ord($b[$i]);
    $o .= $cm && isset($cm['m'][$c]) ? $cm['m'][$c] : ($w === 1 ? mb_convert_encoding($b[$i], 'UTF-8', 'Windows-1252') : '');
    $wd += $f && isset($f['w'][$c]) ? $f['w'][$c] : ($w === 1 ? ($c >= 32 && $c <= 126 ? PDF_HELV[$c - 32] : 556) : ($f['dw'] ?? 500));
  }
  return [$o, $wd];
}
function pdf_a85(string $s): string {
  $s = preg_replace('/\s+/', '', $s); if (substr($s, 0, 2) === '<~') $s = substr($s, 2); $p = strpos($s, '~>'); if ($p !== false) $s = substr($s, 0, $p);
  $out = ''; $tuple = []; $n = strlen($s);
  for ($i = 0; $i < $n; $i++) { $c = $s[$i]; if ($c === 'z' && !$tuple) { $out .= "\0\0\0\0"; continue; } $o = ord($c) - 33; if ($o < 0 || $o > 84) continue; $tuple[] = $o;
    if (count($tuple) === 5) { $v = 0; foreach ($tuple as $t) $v = $v * 85 + $t; $out .= pack('N', $v & 0xFFFFFFFF); $tuple = []; } }
  if ($tuple) { $k = count($tuple); while (count($tuple) < 5) $tuple[] = 84; $v = 0; foreach ($tuple as $t) $v = $v * 85 + $t; $out .= substr(pack('N', $v & 0xFFFFFFFF), 0, $k - 1); }
  return $out;
}
function pdf_decode(string $dict, string $data): ?string {
  $flt = preg_match('/\/Filter\s*(\[[^\]]*\]|\/\w+)/', $dict, $fm) ? preg_split('/\s+/', trim(str_replace(['[', ']', '/'], ' ', $fm[1]))) : [];
  foreach ($flt as $fn) {
    if ($fn === 'ASCII85Decode' || $fn === 'A85') $data = pdf_a85($data);
    elseif ($fn === 'FlateDecode' || $fn === 'Fl') { $d = @gzuncompress($data); if ($d === false) $d = @gzinflate($data); if ($d === false) $d = @gzinflate(substr($data, 2)); if ($d === false) return null; $data = $d; }
    elseif ($fn === 'ASCIIHexDecode' || $fn === 'AHx') $data = hex2bin(preg_replace('/[^0-9a-f]/i', '', rtrim($data, '>'))) ?: '';
    else return null;   // Bilder (DCT/JBIG2 …) brauchen wir nicht
  }
  return $data;
}
/* Alle Objekte lesen (inkl. komprimierter Objekt-Streams) */
function pdf_objects(string $bin): array {
  $obj = [];
  if (!preg_match_all('/(?<![0-9])(\d+)\s+(\d+)\s+obj\b/', $bin, $m, PREG_OFFSET_CAPTURE)) return $obj;
  $cnt = count($m[0]);
  for ($i = 0; $i < $cnt; $i++) {
    $num = (int)$m[1][$i][0]; $start = $m[0][$i][1] + strlen($m[0][$i][0]);
    $end = strpos($bin, 'endobj', $start); if ($end === false) $end = $i + 1 < $cnt ? $m[0][$i + 1][1] : strlen($bin);
    $body = substr($bin, $start, $end - $start);
    if (preg_match('/^(.*?)\bstream\r?\n/s', $body, $sm)) {
      $dict = $sm[1]; $ds = strlen($sm[0]); $de = strrpos($body, 'endstream'); $raw = $de !== false ? substr($body, $ds, $de - $ds) : substr($body, $ds);
      if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dict, $lm) && (int)$lm[1] <= strlen($raw)) $raw = substr($raw, 0, (int)$lm[1]); else $raw = rtrim($raw, "\r\n");
      $skip = preg_match('/\/Subtype\s*\/Image|\/FontFile|\/Length1|\/Subtype\s*\/(Type1C|CIDFontType0C|OpenType)/', $dict);
      $obj[$num] = ['d' => $dict, 's' => $skip ? null : pdf_decode($dict, $raw)];
    } else $obj[$num] = ['d' => $body, 's' => null];
  }
  foreach ($obj as $o) {
    if ($o['s'] === null || !preg_match('/\/Type\s*\/ObjStm/', $o['d'])) continue;
    $first = preg_match('/\/First\s+(\d+)/', $o['d'], $fm) ? (int)$fm[1] : 0; $n = preg_match('/\/N\s+(\d+)/', $o['d'], $nm) ? (int)$nm[1] : 0;
    $hdr = preg_split('/\s+/', trim(substr($o['s'], 0, $first))); $list = [];
    for ($k = 0; $k + 1 < count($hdr) && $k / 2 < $n; $k += 2) $list[] = [(int)$hdr[$k], (int)$hdr[$k + 1]];
    foreach ($list as $j => [$on, $off]) { $len = isset($list[$j + 1]) ? $list[$j + 1][1] - $off : null; $body = $len === null ? substr($o['s'], $first + $off) : substr($o['s'], $first + $off, $len); if (!isset($obj[$on])) $obj[$on] = ['d' => $body, 's' => null]; }
  }
  return $obj;
}
function pdf_cmap(string $s): array {
  $w = preg_match('/begincodespacerange\s*<([0-9a-fA-F]+)>/', $s, $m) ? max(1, (int)(strlen($m[1]) / 2)) : 2; $map = [];
  $u = function (string $h) { $h = preg_replace('/[^0-9a-f]/i', '', $h); if (strlen($h) % 4) $h = str_pad($h, (int)ceil(strlen($h) / 4) * 4, '0', STR_PAD_LEFT); return mb_convert_encoding(hex2bin($h) ?: '', 'UTF-8', 'UTF-16BE'); };
  if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $s, $bc)) foreach ($bc[1] as $blk) if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]*)>/', $blk, $pp, PREG_SET_ORDER)) foreach ($pp as $p) $map[hexdec($p[1])] = $u($p[2]);
  if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $s, $br)) foreach ($br[1] as $blk) {
    if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*(<[0-9a-fA-F]+>|\[[^\]]*\])/', $blk, $pp, PREG_SET_ORDER)) foreach ($pp as $p) {
      $lo = hexdec($p[1]); $hi = min(hexdec($p[2]), $lo + 5000);
      if ($p[3][0] === '[') { preg_match_all('/<([0-9a-fA-F]+)>/', $p[3], $ds); foreach ($ds[1] as $k => $d) if ($lo + $k <= $hi) $map[$lo + $k] = $u($d); }
      else { $base = preg_replace('/[<>]/', '', $p[3]); $bv = hexdec(substr($base, -4)); $pre = substr($base, 0, -4);
        for ($c = $lo; $c <= $hi; $c++) $map[$c] = $u($pre . str_pad(dechex($bv + $c - $lo), 4, '0', STR_PAD_LEFT)); }
    }
  }
  return ['b' => $w, 'm' => $map];
}
function pdf_resolve(array $obj, string $d, string $key): string {   // Wert eines Schlüssels: Inline-Dictionary oder Verweis
  if (preg_match('/\/' . $key . '\s+(\d+)\s+\d+\s+R/', $d, $m)) return $obj[(int)$m[1]]['d'] ?? '';
  $p = strpos($d, '/' . $key); if ($p === false) return ''; $q = strpos($d, '<<', $p); if ($q === false) return '';
  $lvl = 0; $n = strlen($d); for ($i = $q; $i < $n - 1; $i++) { $t = substr($d, $i, 2); if ($t === '<<') { $lvl++; $i++; } elseif ($t === '>>') { $lvl--; $i++; if (!$lvl) return substr($d, $q, $i - $q + 1); } }
  return '';
}
function pdf_page_lines(string $data, array $fonts): array {
  $lines = [];
  if (!preg_match_all('/\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>|\[|\]|-?\d*\.?\d+|\/[^\s\/\[\]()<>]+|[A-Za-z\'"*]+/s', $data, $tk)) return $lines;
  $ch = []; $st = []; $inArr = false; $arr = ''; $x = 0; $y = 0; $lx = 0; $ly = 0; $lead = 12; $seq = 0; $ctm = [1, 0, 0, 1, 0, 0]; $cst = []; $cm = null; $fs = 10; $ta = 1;
  $emit = function (array $tw) use (&$ch, &$x, &$y, &$seq, &$ctm, &$fs, &$ta) { [$t, $wd] = $tw; $sc = abs($ctm[0]) ?: 1; $em = $fs * $ta * $sc; $w = $wd / 1000 * $fs * $ta;
    if (trim($t) !== '') { $X = $ctm[0] * $x + $ctm[2] * $y + $ctm[4]; $Y = $ctm[1] * $x + $ctm[3] * $y + $ctm[5]; $ch[] = [round($Y), $X, $t, $seq++, $X + $w * $sc, $em]; } $x += $w; };
  foreach ($tk[0] as $t) {
    if ($t === '[') { $inArr = true; $arr = ['', 0]; continue; }
    if ($t === ']') { $inArr = false; $st[] = ['arr', $arr]; continue; }
    if ($t[0] === '(' || $t[0] === '<') { $tw = pdf_str(substr($t, 1, -1), $t[0] === '<', $cm); if ($inArr) { $arr[0] .= $tw[0]; $arr[1] += $tw[1]; } else $st[] = ['s', $tw]; continue; }
    if (is_numeric($t)) { if ($inArr) { if ((float)$t < -180 && !preg_match('/\s$/u', $arr[0])) $arr[0] .= ' '; $arr[1] -= (float)$t; } else $st[] = ['n', (float)$t]; continue; }
    if ($t[0] === '/') { $st[] = ['name', substr($t, 1)]; continue; }
    $nv = function ($k) use ($st) { $e = $st[count($st) - $k] ?? null; return $e && $e[0] === 'n' ? $e[1] : 0.0; };
    switch ($t) {
      case 'BT': $x = $lx = 0; $y = $ly = 0; break;
      case 'q': $cst[] = $ctm; break;
      case 'Q': if ($cst) $ctm = array_pop($cst); break;
      case 'cm': $m6 = [$nv(6), $nv(5), $nv(4), $nv(3), $nv(2), $nv(1)]; $o = $ctm;
        $ctm = [$m6[0] * $o[0] + $m6[1] * $o[2], $m6[0] * $o[1] + $m6[1] * $o[3], $m6[2] * $o[0] + $m6[3] * $o[2], $m6[2] * $o[1] + $m6[3] * $o[3], $m6[4] * $o[0] + $m6[5] * $o[2] + $o[4], $m6[4] * $o[1] + $m6[5] * $o[3] + $o[5]]; break;
      case 'Tf': $e = $st[count($st) - 2] ?? null; $cm = $e && $e[0] === 'name' ? ($fonts[$e[1]] ?? null) : null; $fs = abs($nv(1)) ?: $fs; break;
      case 'Td': case 'TD': $lx += $nv(2) * $ta; $ly += $nv(1) * $ta; $x = $lx; $y = $ly; if ($t === 'TD') $lead = -$nv(1); break;
      case 'Tm': $ta = abs($nv(6)) ?: 1; $lx = $x = $nv(2); $ly = $y = $nv(1); break;
      case 'TL': $lead = $nv(1); break;
      case 'T*': $ly -= $lead; $x = $lx; $y = $ly; break;
      case 'Tj': $e = end($st); if ($e && $e[0] === 's') $emit($e[1]); break;
      case "'": case '"': $ly -= $lead; $x = $lx; $y = $ly; $e = end($st); if ($e && $e[0] === 's') $emit($e[1]); break;
      case 'TJ': $e = end($st); if ($e && $e[0] === 'arr') $emit($e[1]); break;
    }
    if (count($st) > 40) $st = array_slice($st, -12);
  }
  $rows = [];
  foreach ($ch as $c) { $k = null; foreach ($rows as $ry => $_) if (abs($ry - $c[0]) <= max(2, $c[5] * .3)) { $k = $ry; break; } if ($k === null) $k = $c[0]; $rows[$k][] = $c; }
  krsort($rows);
  foreach ($rows as $cs) { usort($cs, fn($a, $b) => $a[1] <=> $b[1] ?: $a[3] <=> $b[3]); $line = ''; $px = null;
    foreach ($cs as $c) { $gap = $px === null ? 0 : $c[1] - $px; $line .= $px === null ? '' : ($gap > $c[5] * .6 ? ' | ' : ($gap > $c[5] * .12 && !preg_match('/\s$/u', $line) && !preg_match('/^\s/u', $c[2]) ? ' ' : '')); $line .= $c[2]; $px = $c[4]; }
    $lines[] = $line; }
  return $lines;
}
/* v53: einfacher PDF-Textleser (ohne Zusatzprogramme) – für hochgeladene Einsatzpläne.
   Unterstützt Flate/ASCII85, Objekt-Streams und ToUnicode-Zeichentabellen (Word/Excel/Browser-PDFs).
   Eingescannte PDFs (nur Bilder) enthalten keinen Text. */
function pdf_text(string $bin): string {
  $obj = pdf_objects($bin); $lines = []; $cmaps = [];
  $num = function ($v) use ($obj) { return preg_match('/^\s*(\d+)\s+\d+\s+R/', $v, $m) ? trim($obj[(int)$m[1]]['d'] ?? '') : $v; };
  $fontInfo = function (int $fn) use ($obj, &$cmaps, $num) {
    $fo = $obj[$fn]['d'] ?? ''; $info = ['cm' => null, 'w' => [], 'dw' => 500, 'b' => preg_match('/\/Subtype\s*\/Type0/', $fo) ? 2 : 1];
    if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $fo, $tu)) { $tn = (int)$tu[1]; if (!array_key_exists($tn, $cmaps)) $cmaps[$tn] = isset($obj[$tn]['s']) ? pdf_cmap($obj[$tn]['s']) : null; $info['cm'] = $cmaps[$tn]; if ($info['cm']) $info['b'] = $info['cm']['b']; }
    if ($info['b'] === 1) {
      $fc = preg_match('/\/FirstChar\s+(\d+)/', $fo, $m) ? (int)$m[1] : 0;
      $ws = preg_match('/\/Widths\s*(\[[^\]]*\]|\d+\s+\d+\s+R)/', $fo, $m) ? $num($m[1]) : '';
      if ($ws !== '' && preg_match_all('/-?\d*\.?\d+/', $ws, $nn)) foreach ($nn[0] as $k => $v) $info['w'][$fc + $k] = (float)$v;
    } else {
      $df = preg_match('/\/DescendantFonts\s*(\[[^\]]*\]|\d+\s+\d+\s+R)/', $fo, $m) ? $num($m[1]) : '';
      $cid = preg_match('/(\d+)\s+\d+\s+R/', $df, $m) ? ($obj[(int)$m[1]]['d'] ?? '') : '';
      if (preg_match('/\/DW\s+(\d+)/', $cid, $m)) $info['dw'] = (int)$m[1]; else $info['dw'] = 1000;
      $W = ''; if (preg_match('/\/W\s*(\d+\s+\d+\s+R)/', $cid, $m)) $W = $num($m[1]); elseif (($p = strpos($cid, '/W')) !== false && ($q = strpos($cid, '[', $p)) !== false) { $lvl = 0; for ($i = $q; $i < strlen($cid); $i++) { if ($cid[$i] === '[') $lvl++; elseif ($cid[$i] === ']' && !--$lvl) { $W = substr($cid, $q, $i - $q + 1); break; } } }
      if ($W !== '' && preg_match_all('/\[|\]|-?\d*\.?\d+/', trim($W), $tk)) { $t = $tk[0]; array_shift($t); $i = 0; $n = count($t);
        while ($i < $n) { if ($t[$i] === ']') break; $c0 = (int)$t[$i];
          if (($t[$i + 1] ?? '') === '[') { $i += 2; $k = 0; while ($i < $n && $t[$i] !== ']') { $info['w'][$c0 + $k++] = (float)$t[$i]; $i++; } $i++; }
          else { $c1 = (int)($t[$i + 1] ?? $c0); $wv = (float)($t[$i + 2] ?? 0); for ($c = $c0; $c <= min($c1, $c0 + 20000); $c++) $info['w'][$c] = $wv; $i += 3; } } }
    }
    return $info; };
  $fontCache = [];
  $fontsOf = function (string $res) use ($obj, $fontInfo, &$fontCache) { $f = []; $fd = pdf_resolve($obj, $res, 'Font');
    if ($fd !== '' && preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+\d+\s+R/', $fd, $mm, PREG_SET_ORDER)) foreach ($mm as $e) { $fn = (int)$e[2]; $f[$e[1]] = $fontCache[$fn] ??= $fontInfo($fn); }
    return $f; };
  $pages = 0;
  foreach ($obj as $num => $o) {
    if (!preg_match('/\/Type\s*\/Page(?!s)\b/', $o['d'])) continue; $pages++;
    $res = pdf_resolve($obj, $o['d'], 'Resources'); $par = $o['d']; $guard = 0;
    while ($res === '' && $guard++ < 10 && preg_match('/\/Parent\s+(\d+)\s+\d+\s+R/', $par, $pm)) { $par = $obj[(int)$pm[1]]['d'] ?? ''; $res = pdf_resolve($obj, $par, 'Resources'); }
    $fonts = $fontsOf($res); $content = '';
    if (preg_match('/\/Contents\s*(\[[^\]]*\]|\d+\s+\d+\s+R)/', $o['d'], $cm) && preg_match_all('/(\d+)\s+\d+\s+R/', $cm[1], $refs))
      foreach ($refs[1] as $r) { $co = $obj[(int)$r] ?? null; if ($co && $co['s'] === null && preg_match('/^\s*\[/', $co['d']) && preg_match_all('/(\d+)\s+\d+\s+R/', $co['d'], $r2)) { foreach ($r2[1] as $rr) $content .= "\n" . ($obj[(int)$rr]['s'] ?? ''); } else $content .= "\n" . ($co['s'] ?? ''); }
    /* Formular-XObjects (z. B. Tabellen als eigene Objekte) mitnehmen */
    $xo = pdf_resolve($obj, $res, 'XObject');
    if ($xo !== '' && preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+\d+\s+R/', $xo, $xm, PREG_SET_ORDER)) foreach ($xm as $e) { $xd = $obj[(int)$e[2]] ?? null; if ($xd && $xd['s'] !== null && preg_match('/\/Subtype\s*\/Form/', $xd['d'])) $content .= "\n" . $xd['s']; }
    array_push($lines, ...pdf_page_lines($content, $fonts));
  }
  if (!$pages) foreach ($obj as $o) if ($o['s'] !== null && strpos($o['s'], 'BT') !== false) array_push($lines, ...pdf_page_lines($o['s'], []));
  $out = []; foreach ($lines as $l) { $l = trim(preg_replace('/[ \t]+/', ' ', preg_replace('/[\x00-\x08\x0B-\x1F]/', '', $l))); if ($l !== '' && $l !== '|') $out[] = $l; }
  return implode("\n", $out);
}
/* ---------- v54: Soziales, Spaces, Wissen ---------- */
const REACT_EMOJI = ['👍', '❤️', '😂', '🎉', '😮', '🙏', '+1'];
const WIKI_CATS = ['naht', 'lagerung', 'hygiene', 'technik', 'glossar'];
const KUDOS_TAGS = ['danke', 'hilfsbereit', 'teamplayer', 'op', 'lernen', 'motivation'];
const WIKI_SEED = <<<'WIKI_SEED_JSON'
[{"cat": "naht", "title": "Grundlagen: Einteilung von Nahtmaterial", "tags": "resorbierbar, monofil, geflochten", "body": "## Resorbierbar oder nicht resorbierbar\n- **Resorbierbar:** wird im Körper abgebaut (meist durch Hydrolyse). Für Gewebe, die nur vorübergehend Halt brauchen, z. B. Subkutis, Muskulatur, Darm, Faszie (je nach Hausstandard).\n- **Nicht resorbierbar:** bleibt dauerhaft im Gewebe oder wird später gezogen. Für Hautnähte, Gefäße, Sehnen, Fixierung von Implantaten/Netzen.\n\n## Monofil oder polyfil (geflochten)\n- **Monofil:** ein einzelner Faden. Glatt, gleitet gut durchs Gewebe, kaum Dochtwirkung (geringeres Infektionsrisiko). Nachteil: steifer, Knoten halten schlechter → mehr Knoten nötig.\n- **Polyfil/geflochten:** aus vielen Einzelfasern. Weich, gute Knotensicherheit. Nachteil: Dochtwirkung, mehr Gewebereibung (oft beschichtet).\n\n## Natürlich oder synthetisch\nHeute werden fast nur noch synthetische Fäden verwendet; Seide (natürlich, nicht resorbierbar) ist teils noch im Einsatz.\n\n## Merke\nWelcher Faden für welche Schicht genommen wird, legt der jeweilige **Hausstandard bzw. der/die Operateur*in** fest – immer im OP-Standard/der Richtkarte nachschauen."}, {"cat": "naht", "title": "Fadenstärken (USP und metrisch)", "tags": "USP, EP, Stärke", "body": "## Zwei Angaben auf jeder Packung\n- **USP** (United States Pharmacopeia): z. B. 2-0, 3-0, 4-0. Je **mehr Nullen**, desto **dünner** der Faden. 0 ist dicker als 2-0; 1 und 2 sind noch dicker.\n- **Metrisch (EP/Ph. Eur.):** Durchmesser in 1/10 mm, z. B. metric 3 = 0,3 mm.\n\n## Grobe Orientierung (Beispiele)\n- **1 / 0:** Faszie, Bauchdecke\n- **2-0 / 3-0:** Subkutis, Muskulatur, Darm, Haut am Körperstamm\n- **4-0 / 5-0:** Haut im Gesicht/an den Händen, feine Strukturen\n- **6-0 bis 10-0:** Gefäße, Nerven, Augen, Mikrochirurgie\n\nImmer nach Anforderung bzw. Richtkarte des Hauses richten."}, {"cat": "naht", "title": "Häufige Fäden im Überblick", "tags": "Vicryl, PDS, Prolene, Monocryl, Ethilon, Seide", "body": "*Handelsnamen nur als Beispiele – im Haus können andere Hersteller verwendet werden.*\n\n## Resorbierbar\n- **Polyglactin 910** (z. B. Vicryl®): geflochten, mittelfristig resorbierbar. Sehr häufig für Subkutis, Muskulatur, Ligaturen. Als *rapide* Variante schneller resorbierbar (z. B. Hautnaht bei Kindern, Schleimhaut).\n- **Poliglecapron 25** (z. B. Monocryl®): monofil, kurzfristig resorbierbar. Beliebt für intrakutane Hautnähte.\n- **Polydioxanon** (z. B. PDS®): monofil, langfristig resorbierbar. Z. B. Fasziennaht, Bauchdecke, Darm.\n\n## Nicht resorbierbar\n- **Polypropylen** (z. B. Prolene®): monofil, sehr glatt, gewebefreundlich. Gefäßchirurgie, Netzfixierung, Hautnaht.\n- **Polyamid** (z. B. Ethilon®): monofil. Hautnähte.\n- **Polyester** (z. B. Ethibond®): geflochten, sehr reißfest. Herzklappen, Sehnen, Orthopädie.\n- **Seide:** geflochten, natürlich. Fixierung von Drainagen, Ligaturen.\n- **Stahldraht:** Sternumverschluss, Cerclagen.\n\nResorptionszeiten unterscheiden sich je nach Produkt – Angaben auf der Packung beachten."}, {"cat": "naht", "title": "Nadeln: Form, Spitze, Kennzeichnung", "tags": "Rundkörper, schneidend, 1/2-Kreis", "body": "## Nadelkrümmung\n- **1/2-Kreis:** am häufigsten, für die meisten Gewebe in der Tiefe.\n- **3/8-Kreis:** typisch für Hautnaht.\n- **5/8-Kreis:** für sehr enge, tiefe Räume (z. B. Becken).\n- **Gerade Nadel:** z. B. Haut, Sehnennaht (ohne Nadelhalter geführt).\n\n## Nadelspitze / Querschnitt\n- **Rundkörper (taper):** schiebt das Gewebe auseinander, ohne zu schneiden. Für weiche Gewebe: Darm, Gefäße, Muskulatur, Peritoneum.\n- **Schneidend / umgekehrt schneidend:** schneidet sich durch festes Gewebe. Für Haut, Faszie, Sehnen.\n- **Rundkörper mit Trokarspitze / stumpfe Spitze:** Sonderformen, z. B. für verkalkte Gefäße bzw. Leber/Niere (stumpf = Schutz vor Stichverletzung).\n\n## Packung lesen\nAuf der Packung stehen u. a. Fadenmaterial, Farbe, Stärke (USP + metrisch), Fadenlänge, Nadelform als Symbol, Nadellänge in mm und die Krümmung. Code der Nadel (Herstellerkürzel) lernt man am schnellsten über die Richtkarten.\n\n## Sicherheit\nNadeln immer im Nadelhalter oder in der Nadelbox ablegen, nie lose auf dem Instrumentiertisch. Nadeln gehören zur **Zählkontrolle**."}, {"cat": "naht", "title": "Nadelhalter richtig einspannen und anreichen", "tags": "anreichen, Nadelhalter, Zählkontrolle", "body": "## Einspannen\n- Nadel im **hinteren Drittel bis zur Mitte** fassen (nicht direkt am Öhr/Fadenansatz, nicht an der Spitze).\n- Maulspitze des Nadelhalters, Nadel im rechten Winkel zum Nadelhalter.\n- Nadelspitze zeigt beim Anreichen zur Operateurin/zum Operateur hin bzw. so, wie es im Haus üblich ist (Rechts-/Linkshänder beachten!).\n\n## Anreichen\n- Mit Blick auf das OP-Feld, Faden so führen, dass er sich nicht verheddert.\n- Instrument mit leichtem Druck in die Hand legen, sodass es ohne Umgreifen benutzt werden kann.\n- Gebrauchte Nadel im Austausch zurücknehmen und sicher ablegen.\n\n## Zählen\nAlle Nadeln werden vor Beginn, vor dem Verschluss von Körperhöhlen und am Ende gezählt und dokumentiert."}, {"cat": "hygiene", "title": "Chirurgische Händedesinfektion", "tags": "Händedesinfektion, Einwirkzeit", "body": "## Ablauf (Grundprinzip, Hausstandard beachten)\n1. Schmuck, Uhren, künstliche Nägel sind tabu; Fingernägel kurz.\n2. Hände und Unterarme waschen nur, wenn sie sichtbar verschmutzt sind bzw. vor dem ersten Eingriff des Tages (danach ausreichend Zeit zum Trocknen).\n3. Händedesinfektionsmittel in mehreren Portionen auf Hände und Unterarme bis zum Ellenbogen einreiben; Hände dabei **über Ellenbogenniveau** halten.\n4. Hände und Unterarme müssen während der **gesamten Einwirkzeit** (laut Herstellerangabe, häufig 1,5 bis 3 Minuten) feucht bleiben.\n5. Besonders auf Fingerkuppen, Nagelfalze, Daumen und Fingerzwischenräume achten.\n6. Hände vollständig lufttrocknen lassen, erst dann steril ankleiden.\n\n## Merke\nAlkoholische Händedesinfektion ersetzt nicht das Händewaschen bei Verschmutzung – aber häufiges Waschen schadet der Haut. Hautschutz und -pflege gehören dazu."}, {"cat": "hygiene", "title": "Steriles Ankleiden und Handschuhe", "tags": "geschlossene Technik, Kittel", "body": "## Steriler Kittel\n- Kittel nur innen anfassen, frei vor dem Körper entfalten, in die Ärmel schlüpfen.\n- Bei der **geschlossenen Technik** bleiben die Hände in den Ärmelbündchen, bis die Handschuhe angezogen sind.\n- Die unsterile Person (Springer*in) schließt den Kittel hinten; Gürtel über die Drehkarte bzw. steril schließen.\n\n## Steriler Bereich am Körper\nVorne von Brust bis Taille/Tischhöhe und die Ärmel bis ca. 5 cm über dem Ellenbogen. Rücken, Schultern und alles unterhalb der Tischkante gelten als **unsteril**.\n\n## Doppelte Handschuhe\nIn vielen Häusern Standard (Schutz bei Perforation). Indikatorhandschuhe zeigen Löcher besser an. Handschuhe bei Perforation sofort wechseln."}, {"cat": "hygiene", "title": "Sterilgut prüfen und anreichen", "tags": "Verpackung, Indikator, Verfallsdatum", "body": "## Vor dem Öffnen prüfen\n- Verpackung **unversehrt**, trocken, sauber?\n- **Sterilisationsindikator** umgeschlagen (Farbumschlag)?\n- **Verfallsdatum** bzw. Lagerfrist nicht überschritten?\n- Richtiges Produkt, richtige Größe?\n\nIst eines davon nicht erfüllt → nicht verwenden, aussortieren und melden.\n\n## Anreichen durch Springer*in\n- Verpackung so öffnen, dass der Inhalt nicht mit der unsterilen Außenseite in Kontakt kommt.\n- Inhalt aus sicherer Entfernung auf den sterilen Tisch geben oder der steril angezogenen Person anreichen.\n- Etiketten/Chargenaufkleber für die Dokumentation aufbewahren (Implantate!)."}, {"cat": "hygiene", "title": "Steriler Tisch und sterile Zone", "tags": "Verhalten, Kontamination", "body": "## Regeln\n- Steril bleibt nur, was sich **auf Tischhöhe und im Blickfeld** befindet.\n- Nicht über sterile Flächen greifen, wenn man unsteril ist; steril angezogen nicht den Rücken zum sterilen Feld drehen.\n- Sterile Personen gehen Rücken an Rücken oder Front an Front aneinander vorbei.\n- Tische erst kurz vor Gebrauch richten; abgedeckte, gerichtete Tische nach Hausstandard nicht unbeaufsichtigt lassen.\n- Feuchte Abdeckungen gelten als kontaminiert (Durchfeuchtung).\n\n## Kontamination – was tun?\nSofort ansagen, kontaminiertes Material verwerfen bzw. Handschuhe/Kittel wechseln, Abdeckung ergänzen. Ehrlichkeit vor Bequemlichkeit: Unsicher = unsteril."}, {"cat": "hygiene", "title": "Zählkontrolle", "tags": "Bauchtücher, Kompressen, Nadeln, Dokumentation", "body": "## Was wird gezählt?\nAlle Materialien, die im Körper zurückbleiben könnten: Bauchtücher, Kompressen, Tupfer, Nadeln, Klingen, Instrumente (nach Hausstandard), Kleinteile.\n\n## Wann?\n- Vor Beginn der Operation (Ausgangszählung)\n- Vor dem Verschluss einer Körperhöhle bzw. vor dem Verschluss jeder Schicht (nach Standard)\n- Am Ende der Operation\n- Bei jedem Personalwechsel (Übergabe)\n\n## Wie?\nLaut, gemeinsam (instrumentierende Person + Springer*in), nach festgelegter Reihenfolge; Ergebnis wird **dokumentiert**. Röntgenkontraststreifen in Textilien ermöglichen im Zweifel eine Röntgenkontrolle.\n\n## Unstimmigkeit\nSofort dem OP-Team melden, suchen, nicht einfach weitermachen. Vorgehen nach Hausstandard (ggf. Röntgen)."}, {"cat": "hygiene", "title": "Instrumentenaufbereitung (AEMP-Kreislauf)", "tags": "Aufbereitung, Sterilisation, AEMP", "body": "## Kreislauf der Medizinprodukte\n1. **Vorbereitung im OP:** grobe Verschmutzungen entfernen, Instrumente geöffnet und trocken (oder nach Standard) in Siebe legen, scharfe/spitze Teile sichern.\n2. **Transport** in geschlossenen Containern zur AEMP (Aufbereitungseinheit für Medizinprodukte).\n3. **Reinigung und Desinfektion** – bevorzugt maschinell im Reinigungs- und Desinfektionsgerät (RDG).\n4. **Kontrolle und Pflege:** Sauberkeit, Funktion, Schäden; Pflegeöl an Gelenken.\n5. **Packen** in Siebe/Container oder Sterilgutverpackung nach Packliste.\n6. **Sterilisation**, meist mit gesättigtem Wasserdampf (z. B. 134 °C), für hitzeempfindliche Produkte Niedertemperaturverfahren.\n7. **Freigabe** nach Prüfung der Prozessparameter, **Lagerung** und Bereitstellung.\n\n## Warum ist das für OTA wichtig?\nWie gut Instrumente aufbereitet werden können, beginnt im OP: Antrocknen vermeiden, Fremdkörper (Tupfer, Nadeln) nie im Sieb lassen, defekte Instrumente kennzeichnen."}, {"cat": "technik", "title": "HF-Chirurgie: monopolar und bipolar", "tags": "Elektrochirurgie, Neutralelektrode, Diathermie", "body": "## Prinzip\nHochfrequenter Wechselstrom erzeugt im Gewebe Wärme → Schneiden oder Koagulieren.\n\n## Monopolar\nStrom fließt von der aktiven Elektrode durch den Körper zur **Neutralelektrode** (NE) zurück.\n- NE möglichst **nah am OP-Gebiet**, auf gut durchblutete Muskulatur (z. B. Oberarm, Oberschenkel), vollflächiger Kontakt.\n- Nicht auf Knochenvorsprünge, Narben, behaarte Haut, Implantate.\n- Strompfad nicht über Metallimplantate oder Herzschrittmacher führen.\n\n## Bipolar\nStrom fließt nur zwischen den beiden Branchen der Pinzette/Klemme. Keine Neutralelektrode nötig, geringeres Risiko für Fehlströme. Für feine Strukturen, Neurochirurgie, Patient*innen mit Schrittmacher.\n\n## Sicherheit\n- Haut trocken halten, keine Flüssigkeitsansammlungen unter der Patientin/dem Patienten (alkoholische Desinfektion vollständig abtrocknen lassen – Brandgefahr!).\n- Kein Kontakt zu Metallteilen des OP-Tisches.\n- Aktive Elektrode im Köcher ablegen, wenn sie nicht benutzt wird.\n- Bei Schrittmachern/ICD: Rücksprache mit Anästhesie, ggf. Umprogrammierung."}, {"cat": "technik", "title": "Laparoskopie-Turm", "tags": "Pneumoperitoneum, CO2, Kamera, Lichtquelle", "body": "## Bestandteile\n- **Monitor(e)**\n- **Kamerasystem** (Kamerakopf + Steuereinheit)\n- **Kaltlichtquelle** mit Lichtleitkabel\n- **CO2-Insufflator** für das Pneumoperitoneum\n- **Saug-Spül-Einheit**\n- ggf. HF-Generator, Ultraschall-/Versiegelungsgerät, Dokumentation\n\n## Vor dem Eingriff\n- Funktionstest aller Geräte, Gasflasche/zentrale CO2-Versorgung prüfen.\n- **Weißabgleich** der Kamera vor dem Einführen der Optik.\n- Anti-Beschlag für die Optik (z. B. Warmhalten/Antibeschlagmittel).\n\n## Achten auf\n- Lichtleitkabel nie mit der Spitze auf die Abdeckung legen, wenn das Licht an ist → **Verbrennungs-/Brandgefahr**.\n- Insufflationsdruck nach Vorgabe (bei Erwachsenen häufig 12 bis 15 mmHg).\n- Kabel und Schläuche sortiert und gesichert führen."}, {"cat": "technik", "title": "Blutsperre / Blutleere", "tags": "Tourniquet, Manschette, Zeit", "body": "## Unterschied\n- **Blutsperre:** Manschette wird aufgepumpt, das Blut bleibt in der Extremität.\n- **Blutleere:** Extremität wird vorher ausgewickelt bzw. hochgelagert, dann Manschette aufgepumpt.\n\n## Wichtige Punkte\n- Manschette an Oberarm/Oberschenkel, faltenfrei, Polsterwatte darunter, vor Feuchtigkeit (Desinfektionsmittel) schützen.\n- Druck nach Vorgabe des Operateurs/der Operateurin bzw. Hausstandard (abhängig von Blutdruck und Extremität).\n- **Zeit dokumentieren** (Anlegen, Öffnen) und ansagen, wenn die übliche Höchstdauer erreicht ist.\n- Kontraindikationen z. B. bei schwerer pAVK, Shunt am Arm, Thrombose – Entscheidung ärztlich."}, {"cat": "technik", "title": "Absaugung, Spülung, Cell Saver", "tags": "Sauger, Spülflüssigkeit, Bilanz", "body": "## Absaugung\nSaugerschlauch steril vom Tisch anreichen, Springer*in schließt an die Saugeinheit an. Füllstand im Blick behalten – Inhalt geht in die **Blutverlust-Bilanz** ein.\n\n## Spülflüssigkeit\nMenge der verwendeten Spüllösung notieren und der Anästhesie mitteilen (Differenz Sauger − Spülung ≈ Blutverlust). Temperatur nach Standard (häufig körperwarm).\n\n## Maschinelle Autotransfusion (Cell Saver)\nBlut aus dem OP-Gebiet wird gesammelt, gewaschen und zurückgegeben. Nicht bei bakterieller Kontamination oder Tumorzellen (je nach Hausstandard/Indikation)."}]
WIKI_SEED_JSON;
const WIKI_SEED2 = <<<'WIKI_SEED_JSON'
[{"title": "Grundprinzipien der OP-Lagerung", "tags": "Grundlagen, Dekubitus, Nervenschäden, Dokumentation", "body": "## Ziele\n- Optimaler Zugang zum OP-Gebiet für das Team\n- Schutz vor Lagerungsschäden (Druck, Zug, Überdehnung, Verbrennung)\n- Freie Atmung, stabiler Kreislauf, Zugang für die Anästhesie (Atemweg, Zugänge)\n\n## Verantwortung\nGelagert wird **im Team** (Operateur*in, Anästhesie, Pflege/OTA) nach dem Lagerungsstandard des Hauses. Die Verantwortung für die Lagerung zur OP liegt ärztlich, die korrekte Durchführung und Kontrolle ist Aufgabe aller Beteiligten.\n\n## Typische Lagerungsschäden\n- **Druckschäden** (Dekubitus) an Knochenvorsprüngen: Hinterkopf, Schulterblätter, Ellenbogen, Kreuzbein, Fersen, Beckenkamm, Knie.\n- **Nervenschäden** durch Druck oder Zug, z. B. *Plexus brachialis* (Arm über 90° abgespreizt oder nach hinten gezogen), *N. ulnaris* (Ellenbogen), *N. radialis* (Oberarm an Kante), *N. peroneus* (Fibulaköpfchen in Steinschnittlage).\n- **Kompartmentsyndrom** bei langer Kompression (z. B. Waden in Beinhaltern).\n- **Augenschäden** in Bauchlage durch Druck.\n- **Verbrennungen**: Feuchtigkeit unter dem Körper bei HF-Chirurgie, Kontakt mit Metallteilen.\n- **Auskühlung**.\n\n## Grundregeln\n- Gelenke möglichst in physiologischer Mittelstellung, Arme max. 90° abgespreizt.\n- Alle Auflagepunkte polstern; kein Haut-zu-Haut- und kein Haut-zu-Metall-Kontakt.\n- Haut trocken halten (Desinfektionsmittel darf nicht unter den Körper laufen).\n- Sicherheitsgurt anlegen, nicht zu straff.\n- Nach jeder Tischverstellung und Umlagerung erneut kontrollieren.\n- Wärmeerhalt (Wärmedecke, Abdecken).\n- Lagerung, Hilfsmittel, Position der Neutralelektrode und Besonderheiten **dokumentieren**.", "cat": "lagerung"}, {"title": "Rückenlage", "tags": "Rückenlage, Standard, Laparotomie, Laparoskopie", "body": "## Einsatz\nHäufigste Lagerung: Laparotomie und Laparoskopie, Eingriffe an Gesicht, Hals, Thorax (ventral), Extremitäten, Gefäßen.\n\n## Durchführung (Beispiel)\n- Patient*in mittig auf dem Tisch, Körperachse gerade.\n- Kopf in Gelring/Kopfkissen in Mittelstellung.\n- **Arme ausgelagert** auf gepolsterten Armauslegern (max. 90°, Handflächen nach oben, Ellenbogen nicht über die Kante) **oder angelagert** am Körper (mit Armschutz/Tuch fixiert, Handflächen zum Körper).\n- Knierolle zur Entlastung der Lendenwirbelsäule, Fersen frei bzw. gepolstert.\n- Sicherheitsgurt oberhalb der Knie.\n\n## Besonders achten auf\nHinterkopf, Schulterblätter, Kreuzbein, Fersen; Ellenbogen (N. ulnaris); Lage der Neutralelektrode; Finger bei Tischverstellungen.", "cat": "lagerung"}, {"title": "Rückenlage mit Kopfreklination (Strumalagerung)", "tags": "Rückenlage, Schilddrüse, Hals", "body": "## Einsatz\nSchilddrüsen- und Nebenschilddrüsen-OP, Tracheotomie, Eingriffe am vorderen Hals.\n\n## Durchführung (Beispiel)\n- Rückenlage, **Schulterrolle bzw. Schulterkissen** quer unter die Schulterblätter, sodass der Hals überstreckt (rekliniert) wird.\n- Kopf in Gelring stabil lagern, Hinterkopf aufliegend – der Kopf darf nicht frei hängen.\n- Oberkörper leicht erhöht (Anti-Trendelenburg, z. B. 15–30°) zur venösen Entlastung.\n- Arme meist **angelagert**.\n- Augen schützen (Augensalbe/Pflaster nach Absprache mit der Anästhesie).\n\n## Besonders achten auf\nÜberstreckung der Halswirbelsäule (Vorerkrankungen erfragen!), Abrutschen bei Oberkörperhochlage, Tubus-/Schlauchführung am Kopf.", "cat": "lagerung"}, {"title": "Rückenlage mit gespreizten Beinen (Spreizlage, „French Position“)", "tags": "Rückenlage, Laparoskopie, Oberbauch, Bariatrie", "body": "## Einsatz\nLaparoskopische Eingriffe im Oberbauch (z. B. Fundoplicatio, Magen, Bariatrie, Leber) und teils Kolonchirurgie – die Operateurin/der Operateur steht zwischen den Beinen.\n\n## Durchführung (Beispiel)\n- Rückenlage, Beine auf getrennten **Beinplatten** gespreizt; Hüfte nur so weit abspreizen, dass keine Zugspannung an den Adduktoren entsteht.\n- Knie leicht gebeugt und gepolstert, Fersen frei.\n- Häufig kombiniert mit **Anti-Trendelenburg** → **Fußstützen** bzw. rutschhemmende Unterlage (z. B. Vakuummatratze) verwenden.\n- Arme aus- oder angelagert nach Standard.\n\n## Besonders achten auf\nAbrutschen bei Tischneigung, Druck an den Waden, Hüftgelenke (Beine gemeinsam und langsam bewegen).", "cat": "lagerung"}, {"title": "Trendelenburg-Lagerung (Kopftieflage)", "tags": "Tischneigung, Unterbauch, Becken, Laparoskopie", "body": "## Einsatz\nEingriffe im Unterbauch und kleinen Becken, v. a. laparoskopisch (Gynäkologie, Urologie, z. B. roboterassistierte Prostatektomie, Rektum): Die Darmschlingen fallen Richtung Oberbauch und geben das OP-Gebiet frei.\n\n## Durchführung (Beispiel)\n- Ausgangslage Rücken- oder Steinschnittlage, dann Tisch kopfwärts absenken (je nach Eingriff ca. 15–30°, bei steiler Kopftieflage auch mehr).\n- **Gegen Abrutschen sichern**: Vakuummatratze oder rutschhemmende Matten; **Schulterstützen** nur nach Hausstandard und gut gepolstert – über dem Schultereckgelenk, nie seitlich am Hals (Plexus brachialis!).\n- Arme meist **angelagert**.\n- Vor dem Abwaschen probeweise kippen und Lage kontrollieren.\n\n## Besonders achten auf\nAbrutschen, Druck an den Schultern, Anstieg von Hirn- und Augeninnendruck, Gesichtsödem, Beatmung (Zwerchfell wird nach oben gedrückt). Tischverstellungen immer ansagen.", "cat": "lagerung"}, {"title": "Anti-Trendelenburg-Lagerung (Oberkörperhochlage)", "tags": "Tischneigung, Oberbauch, Galle, Magen", "body": "## Einsatz\nEingriffe im Oberbauch (z. B. laparoskopische Cholezystektomie, Magen, Bariatrie), Schilddrüse, Kopf- und Halseingriffe: Organe sinken nach unten, venöse Entlastung im OP-Gebiet.\n\n## Durchführung (Beispiel)\n- Ausgangslage Rückenlage oder Spreizlage, Tisch fußwärts absenken (Kopf hoch), häufig mit seitlicher Neigung kombiniert.\n- **Fußstütze** (gepolstert) anbringen, damit die Patientin/der Patient nicht nach unten rutscht.\n\n## Besonders achten auf\nBlutdruckabfall (venöses Blut versackt in den Beinen), Thromboseprophylaxe (z. B. Kompressionsstrümpfe/intermittierende Kompression nach Anordnung), Druck an den Fußsohlen.", "cat": "lagerung"}, {"title": "Bauchlage", "tags": "Bauchlage, Wirbelsäule, dorsal", "body": "## Einsatz\nEingriffe an der Wirbelsäule, am Hinterkopf/Nacken, an der Rückseite der Beine (z. B. Achillessehne), am Gesäß, Pilonidalsinus.\n\n## Durchführung (Beispiel)\n- Narkoseeinleitung in Rückenlage, dann **Umlagern im Team** mit ausreichend Personal; die Anästhesie sichert Kopf und Tubus und gibt das Kommando.\n- Kopf in **Spezial-Kopfschale** (Gesicht nach unten) oder seitlich gedreht nach Standard; **Augen und Nase druckfrei**.\n- Thorax und Becken mit Polstern/Rahmen (z. B. Wilson-Rahmen) unterstützen, **Bauch frei** – sonst Atmung erschwert und venöser Blutstau (mehr Blutung im OP-Gebiet).\n- Brust (v. a. Brustgewebe) und Genitale druckfrei.\n- Arme nach vorn neben den Kopf (max. 90° in Schulter und Ellenbogen) oder angelagert.\n- Knie gepolstert, Unterschenkel/Fußrücken unterpolstert, Zehen frei.\n\n## Besonders achten auf\nAugen (Druck → Sehverlust möglich), Gesicht, Beckenkämme, Knie, Brust; Lage von Tubus, Zugängen und Kathetern nach dem Umlagern.", "cat": "lagerung"}, {"title": "Knie-Ellenbogen-Lage (Häschenstellung)", "tags": "Bauchlage, Wirbelsäule, Bandscheibe", "body": "## Einsatz\nEingriffe an der Lendenwirbelsäule (z. B. Bandscheiben-OP), wenn ein spezielles Lagerungssystem verwendet wird.\n\n## Prinzip\nVariante der Bauchlage: Die Patientin/der Patient „kniet“ auf einer gepolsterten Knieauflage, das Gesäß wird abgestützt, der Bauch hängt frei. Dadurch öffnen sich die Zwischenwirbelräume und der venöse Druck im Bauchraum sinkt (weniger Blutung).\n\n## Durchführung (Beispiel)\n- Umlagern wie bei der Bauchlage, mit Spezialtisch bzw. Lagerungssystem nach Herstellerangabe.\n- Knie, Unterschenkel und Gesäßstütze sehr gut polstern.\n- Kopf, Augen und Arme wie in der Bauchlage lagern.\n\n## Besonders achten auf\nDruck an den Knien, Durchblutung und Venenstau der Beine (Kompartmentsyndrom), Augen und Gesicht; Stabilität bei Tischbewegungen.", "cat": "lagerung"}, {"title": "Klappmesserlage (Jackknife-Lagerung)", "tags": "Bauchlage, Proktologie, Steiß", "body": "## Einsatz\nProktologische Eingriffe von dorsal: Hämorrhoiden, Analfisteln, Fissuren, Pilonidalsinus (Steißbeinfistel).\n\n## Prinzip\nBauchlage, bei der der Tisch in Höhe der Hüfte nach unten abgeknickt wird: Das Gesäß wird zum höchsten Punkt, Kopf und Beine liegen tiefer.\n\n## Durchführung (Beispiel)\n- Bauchlage (siehe dort), Hüfte über dem Knickgelenk des Tisches.\n- Tisch abknicken, ggf. zusätzlich leichte Kopftieflage.\n- Gesäßhälften auf Anforderung mit breiten Pflasterzügeln seitlich auseinanderziehen und am Tisch fixieren (Haut vorher schützen).\n- Becken und Thorax unterpolstern, Genitale druckfrei.\n\n## Besonders achten auf\nKreislauf (Blut versackt in Kopf und Beinen), Atmung, Druckstellen an Becken und Knien, Hautschäden durch Pflasterzüge.", "cat": "lagerung"}, {"title": "Seitenlage", "tags": "Seitenlage, Thorax, Niere, Hüfte, Schulter", "body": "## Einsatz\nEingriffe am Thorax (Thorakotomie, Thorakoskopie), an Niere/Nebenniere (Lumbotomie), Hüftendoprothese über seitlichen Zugang, Schulter, Wirbelsäule (seitlicher Zugang).\n\n## Durchführung (Beispiel)\n- Umlagern im Team nach der Narkoseeinleitung; die zu operierende Seite liegt **oben**.\n- Stabilisieren mit **Stützen an Becken** (Symphyse und Kreuzbein) und ggf. Thorax (Brustbein und Schulterblatt) oder mit Vakuummatratze.\n- **Unteres Bein angewinkelt**, oberes Bein gestreckt, dick gepolstert dazwischen; Knöchel frei.\n- Unterer Arm nach vorn ausgelagert, oberer Arm auf einer Armstütze (Doppelarmstütze) in Schulterhöhe – nicht überstrecken.\n- **Axillarolle** etwas unterhalb der unteren Achsel (nicht direkt in der Achsel), damit Plexus brachialis und Gefäße nicht abgedrückt werden.\n- Kopf so unterlagern, dass die Halswirbelsäule gerade ist; unteres Ohr druckfrei.\n\n## Besonders achten auf\nUnteres Ohr, Schulter, Beckenkamm, Knie (N. peroneus am unteren Bein), Knöchel; Stabilität bei Tischkippung; Puls am unteren Arm kontrollieren.", "cat": "lagerung"}, {"title": "Nierenlagerung (Seitenlage mit Lendenknick)", "tags": "Seitenlage, Niere, Urologie, Lumbotomie", "body": "## Einsatz\nOffene Eingriffe an Niere, Nebenniere oder Harnleiter über einen Flankenschnitt (Lumbotomie).\n\n## Durchführung (Beispiel)\n- Seitenlage (siehe dort), zu operierende Seite oben.\n- Die Flanke (zwischen Rippenbogen und Beckenkamm) liegt über dem **Knickgelenk** des Tisches bzw. über einem Nierenbänkchen.\n- Tisch abknicken, sodass sich die obere Flanke streckt und der Raum zwischen Rippen und Beckenkamm größer wird.\n- Unteres Bein gebeugt, oberes Bein gestreckt; Becken und Thorax gut abstützen.\n- **Vor dem Faszienverschluss** den Tisch auf Anforderung wieder gerade stellen, damit die Naht nicht unter Spannung steht.\n\n## Besonders achten auf\nKreislauf (Kompression der unteren Hohlvene möglich), Druck am unteren Beckenkamm, Stabilität beim Abknicken.", "cat": "lagerung"}, {"title": "Thorakotomie-Lagerung", "tags": "Seitenlage, Thorax, Lunge", "body": "## Einsatz\nOffene Eingriffe an Lunge, Speiseröhre oder Mediastinum über eine seitliche Thorakotomie; ähnlich bei Thorakoskopie (VATS).\n\n## Durchführung (Beispiel)\n- Seitenlage (siehe dort), zu operierende Seite oben.\n- **Oberer Arm nach vorn oben** auf eine gepolsterte Armstütze, sodass das Schulterblatt nach vorn rotiert und der Zugang zu den Rippenzwischenräumen frei wird – nicht über 90° und ohne Zug.\n- Axillarolle unter der unteren Brustwand, unterer Arm nach vorn ausgelagert.\n- Tisch ggf. leicht abknicken, damit sich die Rippenzwischenräume weiten.\n- Beckenstützen und Polster zwischen den Beinen.\n\n## Besonders achten auf\nPlexus brachialis beider Arme, Druck an unterer Schulter und unterem Ohr, Lage des Doppellumentubus (Anästhesie) nach dem Umlagern.", "cat": "lagerung"}, {"title": "Steinschnittlage", "tags": "Steinschnittlage, Gyn, Uro, Proktologie", "body": "## Einsatz\nGynäkologische, urologische und proktologische Eingriffe; transurethrale und vaginale Zugänge (z. B. TUR-B, TUR-P, Hysteroskopie, Kürettage).\n\n## Durchführung (Beispiel)\n- Gesäß bündig mit dem Tischende (bzw. Beinteil abnehmen/abklappen).\n- Beine **gleichzeitig und langsam** in die gepolsterten **Beinhalter** (z. B. Goepel- oder Krückenbeinhalter) heben und am Ende ebenso wieder ablegen – schont die Hüftgelenke und den Kreislauf.\n- Hüfte und Knie gebeugt (Grad nach Eingriff), Beine leicht abgespreizt, ohne Zug an den Adduktoren.\n- **Fibulaköpfchen druckfrei** – Gefahr für den *N. peroneus* (Fußheberschwäche).\n- Waden nur flächig auflegen (Kompartmentsyndrom bei langer OP).\n- Arme ausgelagert oder auf dem Körper; **Finger beim Hochklappen des Beinteils im Blick** (Quetschgefahr).\n\n## Besonders achten auf\nN. peroneus, Waden, Hüftgelenke (v. a. bei Endoprothesen), Kreuzbein, Blutdruckabfall beim Ablegen der Beine.", "cat": "lagerung"}, {"title": "Modifizierte Steinschnittlage (Lloyd-Davies)", "tags": "Steinschnittlage, Rektum, Kolon", "body": "## Einsatz\nEingriffe, bei denen gleichzeitig ein abdominaler und ein perinealer bzw. transanaler Zugang gebraucht wird, z. B. tiefe anteriore Rektumresektion mit Stapler-Anastomose, abdominoperineale Rektumexstirpation, Kolonchirurgie.\n\n## Prinzip\nKombination aus Rückenlage und **flacher** Steinschnittlage: Die Oberschenkel sind nur leicht gebeugt, sodass sie die Instrumente im Bauch nicht behindern; der Damm bleibt zugänglich.\n\n## Durchführung (Beispiel)\n- Gesäß an der Tischkante, Beine in gepolsterten Beinhaltern (z. B. Goepel), Hüfte nur leicht gebeugt, Beine abgespreizt.\n- Häufig zusätzlich Trendelenburg und seitliche Neigung → gegen Abrutschen sichern.\n- Arme meist angelagert.\n\n## Besonders achten auf\nN. peroneus, Waden (lange OP-Dauer → Kompartmentsyndrom), Abrutschen, regelmäßige Kontrolle der Beinposition nach Tischverstellungen.", "cat": "lagerung"}, {"title": "Beach-Chair-Lagerung", "tags": "Sitzend, Schulter, Arthroskopie", "body": "## Einsatz\nSchulterarthroskopie und offene Schultereingriffe (z. B. Rotatorenmanschette, Schulterprothese).\n\n## Durchführung (Beispiel)\n- Halbsitzende Position: Rückenteil des Tisches aufgerichtet (je nach Eingriff etwa 45–80°), Knie gebeugt (Knierolle), Fußstütze.\n- Kopf in einer **Kopfhalterung** sicher fixieren, Halswirbelsäule in Neutralstellung.\n- Die zu operierende Schulter frei über die Tischkante (abnehmbares Schulterteil), Gegenseite gut gepolstert.\n- Operierter Arm frei beweglich oder im Armhalter.\n\n## Besonders achten auf\nBlutdruck: In aufrechter Position ist die Hirndurchblutung gefährdet – die Anästhesie bezieht den Blutdruck auf Kopfhöhe. Außerdem Abrutschen, Druck am Gesäß/Kreuzbein, Nerven am Hals durch zu starke Kopfneigung.", "cat": "lagerung"}, {"title": "Sitzende Lagerung (Neurochirurgie)", "tags": "Sitzend, Neurochirurgie, hintere Schädelgrube", "body": "## Einsatz\nSelten gewordene Lagerung für Eingriffe in der hinteren Schädelgrube und an der oberen Halswirbelsäule.\n\n## Durchführung (Beispiel)\n- Oberkörper aufgerichtet, Beine angehoben (Kreislauf), Kopf nach vorn gebeugt in einer **Dreipunkt-Kopfklemme** (z. B. Mayfield) am Tisch fixiert.\n- Kinn mindestens zwei Querfinger vom Brustbein entfernt (Atemweg, venöser Abfluss).\n\n## Besonders achten auf\n**Venöse Luftembolie** (das OP-Gebiet liegt über Herzniveau) – spezielles Monitoring durch die Anästhesie; Blutdruck, Druckstellen an Gesäß und Fersen, N. ischiadicus. Tischverstellungen nur nach Absprache, da der Kopf fest fixiert ist.", "cat": "lagerung"}, {"title": "Lagerung auf dem Extensionstisch", "tags": "Unfallchirurgie, Hüfte, Femur, Bildwandler", "body": "## Einsatz\nGeschlossene Reposition und Osteosynthese von hüftnahen Femurfrakturen und Femurschaftfrakturen (z. B. Gamma-Nagel/PFNA, DHS, Marknagel) unter Bildwandlerkontrolle.\n\n## Durchführung (Beispiel)\n- Rückenlage auf dem Extensionstisch bzw. mit Extensionsaufsatz.\n- **Gegenzug am Damm** über einen dick gepolsterten **Perinealstab**; Genitale dürfen nicht eingeklemmt werden.\n- Fuß des verletzten Beins gut gepolstert im **Extensionsschuh** fixieren; Reposition durch Zug und Rotation nach Anweisung.\n- Gesundes Bein so lagern, dass der Bildwandler (C-Bogen) frei schwenken kann: in einer Beinschale hoch- und abgespreizt **oder** abgesenkt (je nach Hausstandard).\n- Arm der verletzten Seite über der Brust lagern.\n\n## Besonders achten auf\nDruck am Damm (N. pudendus, Weichteile), Druck und Durchblutung am Fuß im Extensionsschuh, Kompartmentsyndrom am hochgelagerten gesunden Bein, freie Strahlengänge für den Bildwandler.", "cat": "lagerung"}, {"title": "Lagerung zur Kniearthroskopie (Beinhalter)", "tags": "Rückenlage, Knie, Arthroskopie", "body": "## Einsatz\nArthroskopische Knieeingriffe (Meniskus, Kreuzband).\n\n## Durchführung (Beispiel)\n- Rückenlage, Oberschenkel der OP-Seite in einem gepolsterten **Arthroskopie-Beinhalter**, oft mit Blutsperren-Manschette darunter.\n- Beinteil des Tisches abklappen, sodass der Unterschenkel frei hängt und das Knie über 90° gebeugt werden kann.\n- Gesundes Bein in einer gepolsterten Beinschale oder flach mit Fersenschutz lagern.\n\n## Besonders achten auf\nDruck des Beinhalters am Oberschenkel, Zeit der Blutsperre, gesundes Bein (N. peroneus, Druck in der Beinschale).", "cat": "lagerung"}, {"title": "Lagerung zur Sectio (Linksseitenneigung)", "tags": "Rückenlage, Geburtshilfe, Vena cava", "body": "## Einsatz\nKaiserschnitt (Sectio caesarea) und andere Eingriffe in der späten Schwangerschaft.\n\n## Durchführung (Beispiel)\n- Rückenlage mit **Linksneigung** des Tisches bzw. Keil unter der rechten Hüfte (häufig etwa 15°), bis das Kind entwickelt ist.\n- Grund: In flacher Rückenlage drückt die Gebärmutter auf die untere Hohlvene (**Vena-cava-Kompressionssyndrom**) → Blutdruckabfall der Mutter und schlechtere Versorgung des Kindes.\n- Arme meist ausgelagert, Blasenkatheter nach Standard, Neutralelektrode am Oberschenkel.\n\n## Besonders achten auf\nBlutdruck und Übelkeit der Patientin, Abrutschen bei Tischneigung, Wärmeerhalt (auch für das Neugeborene vorbereiten).", "cat": "lagerung"}, {"title": "Lagerung adipöser Patient*innen", "tags": "Grundlagen, Adipositas, Bariatrie", "body": "## Vorbereitung\n- **Maximale Belastbarkeit** von OP-Tisch, Transfersystem und Zubehör prüfen (Herstellerangabe), ggf. Schwerlast-Tisch.\n- Seitliche **Tischverbreiterungen**, lange Sicherheitsgurte, große Polster und Armausleger bereitstellen.\n- Mehr Personal für Transfer und Umlagerung einplanen; Transferhilfen (Rollbrett, Luftkissen-Transfer) nutzen.\n\n## Durchführung (Beispiele)\n- Zur Narkoseeinleitung häufig Oberkörper erhöht („Rampenlagerung“: Ohr und Brustbein auf einer Höhe) – erleichtert Beatmung und Intubation.\n- Hautfalten und Bauchschürze druckfrei lagern, Haut zwischen den Falten trocken halten.\n- Arme nicht über die Tischkante hängen lassen; Gurte nicht einschneiden lassen.\n\n## Besonders achten auf\nDruckstellen (auch an ungewohnten Stellen), Abrutschen bei Tischneigung, Rhabdomyolyse bei sehr langen Eingriffen, Atmung in Rückenlage.", "cat": "lagerung"}, {"title": "Kopffixierung mit Dreipunkt-Klemme (Mayfield)", "tags": "Neurochirurgie, Kopf, Wirbelsäule", "body": "## Einsatz\nNeurochirurgische Eingriffe am Kopf und an der Halswirbelsäule, wenn der Kopf absolut stabil und in einer bestimmten Position gehalten werden muss – in Rücken-, Seiten-, Bauch- oder sitzender Lagerung.\n\n## Prinzip\nDer Kopf wird mit **drei Dornen** (Pins) am Schädelknochen fixiert; die Klemme wird über ein Gelenksystem fest mit dem OP-Tisch verbunden.\n\n## Wichtig\n- Die Pins werden steril angereicht bzw. nach Hausstandard vorbereitet; die Einstichstellen werden desinfiziert.\n- Nach dem Anlegen **keine Tischbewegung** ohne Absprache mit Operateur*in und Anästhesie – der Kopf ist fest mit dem Tisch verbunden.\n- Augen schützen, Tubus und Leitungen spannungsfrei führen.\n- Bei Kindern bzw. dünnem Schädelknochen spezielle Pins oder alternative Kopfhalterungen (Gelring, Kopfschale).", "cat": "lagerung"}, {"title": "Lagerungshilfsmittel im Überblick", "tags": "Grundlagen, Hilfsmittel", "body": "## Polsterung\n- **Gelkissen, Gelringe, Gelmatten**: verteilen den Druck, z. B. unter Kopf, Fersen, Ellenbogen.\n- **Schaumstoffpolster, Knierolle, Fersenpolster**.\n- **Axillarolle**: Schutz von Plexus und Gefäßen in Seitenlage.\n\n## Stabilisierung\n- **Vakuummatratze**: wird um den Körper geformt und durch Absaugen der Luft fest – gegen Abrutschen und zur Stabilisierung in Seitenlage.\n- **Seitenstützen, Becken- und Thoraxstützen**, **Schulterstützen** (Kopftieflage), **Fußstütze** (Oberkörperhochlage), **Sicherheitsgurte**.\n\n## Extremitäten\n- **Armausleger/Armbretter** und **Armhalter** (z. B. Doppelarmstütze in Seitenlage).\n- **Beinhalter** (z. B. Goepel- oder Krückenbeinhalter), **Beinplatten**, **Beinschalen**, Arthroskopie-Beinhalter.\n\n## Kopf\n- Kopfring, Kopfschale (Bauchlage), Kopfhalterung für Beach-Chair, **Dreipunkt-Klemme** (Mayfield).\n\n## Spezialtische und Aufsätze\nExtensionstisch, Schulterteil, Wirbelsäulenrahmen (z. B. Wilson), Handtisch, Schwerlast-Erweiterungen.\n\n## Merke\nHilfsmittel vor Gebrauch auf Sauberkeit und Funktion prüfen, nach Gebrauch nach Hygieneplan aufbereiten. Was verwendet wurde, wird dokumentiert.", "cat": "lagerung"}]
WIKI_SEED_JSON;
const WIKI_SEED3 = <<<'WIKI_SEED_JSON'
[{"cat": "glossar", "title": "anterior / posterior", "tags": "Lage & Richtung", "body": "anterior = vorne gelegen; posterior = hinten gelegen."}, {"cat": "glossar", "title": "apikal / basal", "tags": "Lage & Richtung", "body": "apikal = zur Spitze hin (z. B. Lungenspitze); basal = zur Basis hin."}, {"cat": "glossar", "title": "bilateral", "tags": "Lage & Richtung", "body": "Beidseitig."}, {"cat": "glossar", "title": "unilateral", "tags": "Lage & Richtung", "body": "Einseitig."}, {"cat": "glossar", "title": "ipsilateral", "tags": "Lage & Richtung", "body": "Auf derselben Körperseite."}, {"cat": "glossar", "title": "kontralateral", "tags": "Lage & Richtung", "body": "Auf der gegenüberliegenden Körperseite."}, {"cat": "glossar", "title": "distal / proximal", "tags": "Lage & Richtung", "body": "distal = vom Rumpf entfernt gelegen; proximal = zum Rumpf hin gelegen."}, {"cat": "glossar", "title": "dorsal / ventral", "tags": "Lage & Richtung", "body": "dorsal = rückenwärts; ventral = bauchwärts."}, {"cat": "glossar", "title": "kranial / kaudal", "tags": "Lage & Richtung", "body": "kranial = kopfwärts; kaudal = steißwärts/fußwärts."}, {"cat": "glossar", "title": "lateral / medial", "tags": "Lage & Richtung", "body": "lateral = seitlich, von der Körpermitte weg; medial = zur Körpermitte hin."}, {"cat": "glossar", "title": "median", "tags": "Lage & Richtung", "body": "Genau in der Mittellinie des Körpers gelegen (z. B. mediane Laparotomie)."}, {"cat": "glossar", "title": "palmar / volar", "tags": "Lage & Richtung", "body": "Zur Handfläche hin gelegen."}, {"cat": "glossar", "title": "plantar", "tags": "Lage & Richtung", "body": "Zur Fußsohle hin gelegen."}, {"cat": "glossar", "title": "dorsal (Hand/Fuß)", "tags": "Lage & Richtung", "body": "An Hand und Fuß: zum Hand- bzw. Fußrücken hin."}, {"cat": "glossar", "title": "radial / ulnar", "tags": "Lage & Richtung", "body": "Am Unterarm: radial = zur Daumenseite (Speiche); ulnar = zur Kleinfingerseite (Elle)."}, {"cat": "glossar", "title": "tibial / fibular", "tags": "Lage & Richtung", "body": "Am Unterschenkel: tibial = zur Schienbeinseite; fibular = zur Wadenbeinseite."}, {"cat": "glossar", "title": "superfizial / profund", "tags": "Lage & Richtung", "body": "superfizial = oberflächlich; profund = tief gelegen."}, {"cat": "glossar", "title": "intern / extern", "tags": "Lage & Richtung", "body": "intern = innen gelegen; extern = außen gelegen."}, {"cat": "glossar", "title": "zentral / peripher", "tags": "Lage & Richtung", "body": "zentral = zur Körpermitte bzw. zum Zentrum hin; peripher = zum Rand bzw. zu den Gliedmaßen hin."}, {"cat": "glossar", "title": "sagittal", "tags": "Lage & Richtung", "body": "Ebene bzw. Richtung von vorne nach hinten (teilt den Körper in rechts und links)."}, {"cat": "glossar", "title": "frontal (Ebene)", "tags": "Lage & Richtung", "body": "Ebene parallel zur Stirn (teilt den Körper in vorne und hinten)."}, {"cat": "glossar", "title": "transversal", "tags": "Lage & Richtung", "body": "Querebene; teilt den Körper in oben und unten."}, {"cat": "glossar", "title": "supin / Supination", "tags": "Lage & Richtung", "body": "Auswärtsdrehung (Handfläche nach oben); supine Lage = Rückenlage."}, {"cat": "glossar", "title": "pron / Pronation", "tags": "Lage & Richtung", "body": "Einwärtsdrehung (Handfläche nach unten); prone Lage = Bauchlage."}, {"cat": "glossar", "title": "Abduktion", "tags": "Lage & Richtung", "body": "Abspreizen einer Gliedmaße vom Körper weg."}, {"cat": "glossar", "title": "Adduktion", "tags": "Lage & Richtung", "body": "Heranführen einer Gliedmaße an den Körper."}, {"cat": "glossar", "title": "Flexion", "tags": "Lage & Richtung", "body": "Beugung eines Gelenks."}, {"cat": "glossar", "title": "Extension", "tags": "Lage & Richtung", "body": "Streckung eines Gelenks; in der Unfallchirurgie auch Zug zur Reposition."}, {"cat": "glossar", "title": "Rotation", "tags": "Lage & Richtung", "body": "Drehung um eine Längsachse (Innen- bzw. Außenrotation)."}, {"cat": "glossar", "title": "Reklination", "tags": "Lage & Richtung", "body": "Rückwärtsneigung, z. B. Überstreckung des Kopfes nach hinten."}, {"cat": "glossar", "title": "Inklination", "tags": "Lage & Richtung", "body": "Vorwärtsneigung, z. B. des Kopfes."}, {"cat": "glossar", "title": "intraoperativ", "tags": "Lage & Richtung", "body": "Während der Operation."}, {"cat": "glossar", "title": "präoperativ / postoperativ", "tags": "Lage & Richtung", "body": "Vor bzw. nach der Operation."}, {"cat": "glossar", "title": "perioperativ", "tags": "Lage & Richtung", "body": "Den gesamten Zeitraum um die Operation betreffend (vor, während, nach)."}, {"cat": "glossar", "title": "intraabdominell", "tags": "Lage & Richtung", "body": "Innerhalb der Bauchhöhle."}, {"cat": "glossar", "title": "retroperitoneal", "tags": "Lage & Richtung", "body": "Hinter dem Bauchfell gelegen (z. B. Nieren, Bauchspeicheldrüse, Aorta)."}, {"cat": "glossar", "title": "intraperitoneal", "tags": "Lage & Richtung", "body": "Innerhalb der Bauchfellhöhle gelegen."}, {"cat": "glossar", "title": "subkutan", "tags": "Lage & Richtung", "body": "Unter der Haut (in der Unterhaut)."}, {"cat": "glossar", "title": "intrakutan", "tags": "Lage & Richtung", "body": "In der Haut (z. B. Intrakutannaht)."}, {"cat": "glossar", "title": "transkutan / perkutan", "tags": "Lage & Richtung", "body": "Durch die Haut hindurch."}, {"cat": "glossar", "title": "intravenös (i. v.)", "tags": "Lage & Richtung", "body": "In die Vene."}, {"cat": "glossar", "title": "intramuskulär (i. m.)", "tags": "Lage & Richtung", "body": "In den Muskel."}, {"cat": "glossar", "title": "intraarteriell", "tags": "Lage & Richtung", "body": "In die Arterie."}, {"cat": "glossar", "title": "endoluminal", "tags": "Lage & Richtung", "body": "Im Inneren eines Hohlorgans bzw. Gefäßes."}, {"cat": "glossar", "title": "a- / an-", "tags": "Wortbausteine", "body": "Ohne, nicht (z. B. Anurie = keine Harnausscheidung, aseptisch = keimfrei)."}, {"cat": "glossar", "title": "ab-", "tags": "Wortbausteine", "body": "Weg, von … weg (z. B. Abduktion)."}, {"cat": "glossar", "title": "ad-", "tags": "Wortbausteine", "body": "Zu, hin, heran (z. B. Adduktion)."}, {"cat": "glossar", "title": "-algie", "tags": "Wortbausteine", "body": "Schmerz (z. B. Neuralgie = Nervenschmerz)."}, {"cat": "glossar", "title": "angio-", "tags": "Wortbausteine", "body": "Gefäß (z. B. Angiografie)."}, {"cat": "glossar", "title": "arthro-", "tags": "Wortbausteine", "body": "Gelenk (z. B. Arthroskopie, Arthrodese)."}, {"cat": "glossar", "title": "brady-", "tags": "Wortbausteine", "body": "Langsam (z. B. Bradykardie)."}, {"cat": "glossar", "title": "cholezysto-", "tags": "Wortbausteine", "body": "Gallenblase (z. B. Cholezystektomie)."}, {"cat": "glossar", "title": "-dese", "tags": "Wortbausteine", "body": "Versteifung, Verbindung (z. B. Arthrodese = Gelenkversteifung)."}, {"cat": "glossar", "title": "dys-", "tags": "Wortbausteine", "body": "Fehl-, Störung (z. B. Dysphagie = Schluckstörung)."}, {"cat": "glossar", "title": "-ektomie", "tags": "Wortbausteine", "body": "Wortendung für die (vollständige) operative Entfernung eines Organs, z. B. Appendektomie."}, {"cat": "glossar", "title": "-ämie", "tags": "Wortbausteine", "body": "Blut, im Blut (z. B. Anämie, Bakteriämie)."}, {"cat": "glossar", "title": "endo-", "tags": "Wortbausteine", "body": "Innen, innerhalb (z. B. Endoskopie, Endoprothese)."}, {"cat": "glossar", "title": "epi-", "tags": "Wortbausteine", "body": "Auf, über (z. B. epidural)."}, {"cat": "glossar", "title": "ex- / exo-", "tags": "Wortbausteine", "body": "Heraus, außen (z. B. Exzision, Exstirpation)."}, {"cat": "glossar", "title": "-gramm / -grafie", "tags": "Wortbausteine", "body": "Aufzeichnung bzw. bildgebendes Verfahren (z. B. Angiografie, EKG)."}, {"cat": "glossar", "title": "gastro-", "tags": "Wortbausteine", "body": "Magen (z. B. Gastrektomie, Gastroskopie)."}, {"cat": "glossar", "title": "hämo- / häm-", "tags": "Wortbausteine", "body": "Blut (z. B. Hämatom, Hämostase)."}, {"cat": "glossar", "title": "hemi-", "tags": "Wortbausteine", "body": "Halb (z. B. Hemikolektomie)."}, {"cat": "glossar", "title": "hepato-", "tags": "Wortbausteine", "body": "Leber (z. B. Hepatektomie)."}, {"cat": "glossar", "title": "hyper-", "tags": "Wortbausteine", "body": "Über, zu viel (z. B. Hypertonie)."}, {"cat": "glossar", "title": "hypo-", "tags": "Wortbausteine", "body": "Unter, zu wenig (z. B. Hypotonie, Hypoglykämie)."}, {"cat": "glossar", "title": "hyster-", "tags": "Wortbausteine", "body": "Gebärmutter (z. B. Hysterektomie)."}, {"cat": "glossar", "title": "-itis", "tags": "Wortbausteine", "body": "Entzündung (z. B. Appendizitis, Cholezystitis)."}, {"cat": "glossar", "title": "kardio-", "tags": "Wortbausteine", "body": "Herz (z. B. Kardiologie, Tachykardie)."}, {"cat": "glossar", "title": "kolo- / kol-", "tags": "Wortbausteine", "body": "Dickdarm (z. B. Kolektomie, Koloskopie)."}, {"cat": "glossar", "title": "-lyse", "tags": "Wortbausteine", "body": "Lösung, Auflösung (z. B. Adhäsiolyse, Thrombolyse)."}, {"cat": "glossar", "title": "makro- / mikro-", "tags": "Wortbausteine", "body": "Groß / klein (z. B. Mikrochirurgie)."}, {"cat": "glossar", "title": "mamma- / masto-", "tags": "Wortbausteine", "body": "Brustdrüse (z. B. Mastektomie, Mammografie)."}, {"cat": "glossar", "title": "nephro-", "tags": "Wortbausteine", "body": "Niere (z. B. Nephrektomie)."}, {"cat": "glossar", "title": "neuro-", "tags": "Wortbausteine", "body": "Nerv (z. B. Neurolyse, Neurochirurgie)."}, {"cat": "glossar", "title": "-om", "tags": "Wortbausteine", "body": "Geschwulst, Schwellung (z. B. Lipom, Hämatom, Karzinom)."}, {"cat": "glossar", "title": "-ose", "tags": "Wortbausteine", "body": "Nicht entzündlicher (oft degenerativer) Zustand (z. B. Arthrose, Stenose)."}, {"cat": "glossar", "title": "osteo-", "tags": "Wortbausteine", "body": "Knochen (z. B. Osteosynthese, Osteotomie)."}, {"cat": "glossar", "title": "-ostomie", "tags": "Wortbausteine", "body": "Wortendung für eine operativ angelegte Öffnung bzw. Verbindung, z. B. Kolostomie (künstlicher Darmausgang)."}, {"cat": "glossar", "title": "-otomie", "tags": "Wortbausteine", "body": "Wortendung für das operative Eröffnen/Einschneiden, z. B. Laparotomie."}, {"cat": "glossar", "title": "para-", "tags": "Wortbausteine", "body": "Neben, bei (z. B. paravertebral)."}, {"cat": "glossar", "title": "peri-", "tags": "Wortbausteine", "body": "Um … herum (z. B. perioperativ, Perikard)."}, {"cat": "glossar", "title": "-pexie", "tags": "Wortbausteine", "body": "Operative Befestigung (z. B. Rektopexie, Orchidopexie)."}, {"cat": "glossar", "title": "-plastik", "tags": "Wortbausteine", "body": "Operative Formung bzw. Wiederherstellung (z. B. Hernioplastik, Pyeloplastik)."}, {"cat": "glossar", "title": "-plegie", "tags": "Wortbausteine", "body": "Lähmung (z. B. Hemiplegie, Paraplegie)."}, {"cat": "glossar", "title": "pneumo-", "tags": "Wortbausteine", "body": "Luft bzw. Lunge (z. B. Pneumothorax, Pneumonie)."}, {"cat": "glossar", "title": "poly-", "tags": "Wortbausteine", "body": "Viel (z. B. Polytrauma)."}, {"cat": "glossar", "title": "post-", "tags": "Wortbausteine", "body": "Nach (z. B. postoperativ)."}, {"cat": "glossar", "title": "prä-", "tags": "Wortbausteine", "body": "Vor (z. B. präoperativ)."}, {"cat": "glossar", "title": "-rhaphie", "tags": "Wortbausteine", "body": "Naht (z. B. Herniorrhaphie)."}, {"cat": "glossar", "title": "-rrhagie", "tags": "Wortbausteine", "body": "Blutung, Ausfluss (z. B. Hämorrhagie)."}, {"cat": "glossar", "title": "-skopie", "tags": "Wortbausteine", "body": "Betrachtung, Spiegelung (z. B. Endoskopie, Laparoskopie)."}, {"cat": "glossar", "title": "sub-", "tags": "Wortbausteine", "body": "Unter (z. B. subkutan)."}, {"cat": "glossar", "title": "supra-", "tags": "Wortbausteine", "body": "Über, oberhalb (z. B. suprapubisch)."}, {"cat": "glossar", "title": "tachy-", "tags": "Wortbausteine", "body": "Schnell (z. B. Tachykardie)."}, {"cat": "glossar", "title": "thorako-", "tags": "Wortbausteine", "body": "Brustkorb (z. B. Thorakotomie, Thorakoskopie)."}, {"cat": "glossar", "title": "-tomie", "tags": "Wortbausteine", "body": "Schnitt (z. B. Laparotomie, Osteotomie)."}, {"cat": "glossar", "title": "trans-", "tags": "Wortbausteine", "body": "Durch, hindurch (z. B. transurethral)."}, {"cat": "glossar", "title": "uro-", "tags": "Wortbausteine", "body": "Harn bzw. Harnwege (z. B. Urologie)."}, {"cat": "glossar", "title": "vaso-", "tags": "Wortbausteine", "body": "Gefäß (z. B. Vasokonstriktion)."}, {"cat": "glossar", "title": "Abdomen", "tags": "Anatomie", "body": "Bauch, Bauchraum."}, {"cat": "glossar", "title": "Aorta", "tags": "Anatomie", "body": "Hauptschlagader; verlässt die linke Herzkammer und versorgt den Körperkreislauf."}, {"cat": "glossar", "title": "Appendix vermiformis", "tags": "Anatomie", "body": "Wurmfortsatz am Blinddarm (Zäkum)."}, {"cat": "glossar", "title": "Arteria (A.)", "tags": "Anatomie", "body": "Arterie: Blutgefäß, das Blut vom Herzen wegführt."}, {"cat": "glossar", "title": "Vena (V.)", "tags": "Anatomie", "body": "Vene: Blutgefäß, das Blut zum Herzen hinführt."}, {"cat": "glossar", "title": "Nervus (N.)", "tags": "Anatomie", "body": "Nerv."}, {"cat": "glossar", "title": "Musculus (M.)", "tags": "Anatomie", "body": "Muskel."}, {"cat": "glossar", "title": "Ligamentum (Lig.)", "tags": "Anatomie", "body": "Band (bindegewebige Verbindung, z. B. zwischen Knochen)."}, {"cat": "glossar", "title": "Bursa", "tags": "Anatomie", "body": "Schleimbeutel; verringert Reibung z. B. zwischen Sehne und Knochen."}, {"cat": "glossar", "title": "Faszie", "tags": "Anatomie", "body": "Derbe Bindegewebshülle um Muskeln bzw. Muskelgruppen."}, {"cat": "glossar", "title": "Aponeurose", "tags": "Anatomie", "body": "Flächenhafte Sehnenplatte (z. B. der Bauchmuskeln)."}, {"cat": "glossar", "title": "Kutis / Dermis", "tags": "Anatomie", "body": "Haut bzw. Lederhaut."}, {"cat": "glossar", "title": "Subkutis", "tags": "Anatomie", "body": "Unterhaut (Unterhautfettgewebe)."}, {"cat": "glossar", "title": "Epidermis", "tags": "Anatomie", "body": "Oberhaut, äußerste Hautschicht."}, {"cat": "glossar", "title": "Mukosa", "tags": "Anatomie", "body": "Schleimhaut."}, {"cat": "glossar", "title": "Serosa", "tags": "Anatomie", "body": "Seröse Haut, die Organe in Körperhöhlen überzieht (z. B. Bauchfell)."}, {"cat": "glossar", "title": "Peritoneum", "tags": "Anatomie", "body": "Bauchfell: kleidet die Bauchhöhle aus und überzieht viele Bauchorgane."}, {"cat": "glossar", "title": "Pleura", "tags": "Anatomie", "body": "Brustfell: Rippenfell (Pleura parietalis) und Lungenfell (Pleura visceralis)."}, {"cat": "glossar", "title": "Perikard", "tags": "Anatomie", "body": "Herzbeutel."}, {"cat": "glossar", "title": "Mediastinum", "tags": "Anatomie", "body": "Mittelfellraum zwischen den beiden Lungen (Herz, große Gefäße, Speiseröhre, Luftröhre)."}, {"cat": "glossar", "title": "Diaphragma", "tags": "Anatomie", "body": "Zwerchfell; trennt Brust- und Bauchhöhle, wichtigster Atemmuskel."}, {"cat": "glossar", "title": "Omentum majus", "tags": "Anatomie", "body": "Großes Netz; Bauchfellschürze, die vom Magen über den Darm hängt."}, {"cat": "glossar", "title": "Mesenterium", "tags": "Anatomie", "body": "Gekröse: Bauchfellduplikatur, über die der Dünndarm aufgehängt ist und Gefäße erhält."}, {"cat": "glossar", "title": "Mesokolon", "tags": "Anatomie", "body": "Gekröse des Dickdarms."}, {"cat": "glossar", "title": "Ösophagus", "tags": "Anatomie", "body": "Speiseröhre."}, {"cat": "glossar", "title": "Gaster / Ventriculus", "tags": "Anatomie", "body": "Magen."}, {"cat": "glossar", "title": "Pylorus", "tags": "Anatomie", "body": "Magenpförtner; Übergang vom Magen zum Zwölffingerdarm."}, {"cat": "glossar", "title": "Duodenum", "tags": "Anatomie", "body": "Zwölffingerdarm; erster Abschnitt des Dünndarms."}, {"cat": "glossar", "title": "Jejunum", "tags": "Anatomie", "body": "Leerdarm; mittlerer Abschnitt des Dünndarms."}, {"cat": "glossar", "title": "Ileum", "tags": "Anatomie", "body": "Krummdarm; letzter Abschnitt des Dünndarms."}, {"cat": "glossar", "title": "Zäkum (Caecum)", "tags": "Anatomie", "body": "Blinddarm; Anfang des Dickdarms mit Wurmfortsatz."}, {"cat": "glossar", "title": "Kolon", "tags": "Anatomie", "body": "Grimmdarm, Hauptteil des Dickdarms (aufsteigend, quer, absteigend, Sigma)."}, {"cat": "glossar", "title": "Colon sigmoideum (Sigma)", "tags": "Anatomie", "body": "S-förmiger Abschnitt des Dickdarms vor dem Mastdarm."}, {"cat": "glossar", "title": "Rektum", "tags": "Anatomie", "body": "Mastdarm; letzter Abschnitt des Dickdarms vor dem Analkanal."}, {"cat": "glossar", "title": "Anus", "tags": "Anatomie", "body": "After."}, {"cat": "glossar", "title": "Hepar", "tags": "Anatomie", "body": "Leber."}, {"cat": "glossar", "title": "Vesica biliaris (Gallenblase)", "tags": "Anatomie", "body": "Gallenblase; speichert und konzentriert Galle."}, {"cat": "glossar", "title": "Ductus choledochus", "tags": "Anatomie", "body": "Hauptgallengang; mündet gemeinsam mit dem Pankreasgang in das Duodenum."}, {"cat": "glossar", "title": "Ductus cysticus", "tags": "Anatomie", "body": "Gallenblasengang; verbindet Gallenblase und Hauptgallengang. Wird bei der Cholezystektomie geclippt."}, {"cat": "glossar", "title": "Arteria cystica", "tags": "Anatomie", "body": "Gallenblasenarterie; wird bei der Cholezystektomie geclippt und durchtrennt."}, {"cat": "glossar", "title": "Calot-Dreieck", "tags": "Anatomie", "body": "Dreieck aus Ductus cysticus, Ductus hepaticus communis und Leberunterrand, in dem die A. cystica verläuft – wichtig bei der Cholezystektomie."}, {"cat": "glossar", "title": "Pankreas", "tags": "Anatomie", "body": "Bauchspeicheldrüse."}, {"cat": "glossar", "title": "Lien / Splen", "tags": "Anatomie", "body": "Milz."}, {"cat": "glossar", "title": "Ren", "tags": "Anatomie", "body": "Niere."}, {"cat": "glossar", "title": "Ureter", "tags": "Anatomie", "body": "Harnleiter; verbindet Nierenbecken und Harnblase."}, {"cat": "glossar", "title": "Vesica urinaria", "tags": "Anatomie", "body": "Harnblase."}, {"cat": "glossar", "title": "Urethra", "tags": "Anatomie", "body": "Harnröhre."}, {"cat": "glossar", "title": "Prostata", "tags": "Anatomie", "body": "Vorsteherdrüse des Mannes; umschließt den Anfang der Harnröhre."}, {"cat": "glossar", "title": "Uterus", "tags": "Anatomie", "body": "Gebärmutter."}, {"cat": "glossar", "title": "Adnexe", "tags": "Anatomie", "body": "„Anhangsgebilde“ der Gebärmutter: Eileiter und Eierstöcke."}, {"cat": "glossar", "title": "Ovar", "tags": "Anatomie", "body": "Eierstock."}, {"cat": "glossar", "title": "Tuba uterina", "tags": "Anatomie", "body": "Eileiter."}, {"cat": "glossar", "title": "Testis", "tags": "Anatomie", "body": "Hoden."}, {"cat": "glossar", "title": "Glandula thyreoidea", "tags": "Anatomie", "body": "Schilddrüse."}, {"cat": "glossar", "title": "Nervus laryngeus recurrens", "tags": "Anatomie", "body": "„Stimmbandnerv“; verläuft hinter der Schilddrüse und kann bei Schilddrüsen-OP geschädigt werden (Heiserkeit) – deshalb oft Neuromonitoring."}, {"cat": "glossar", "title": "Trachea", "tags": "Anatomie", "body": "Luftröhre."}, {"cat": "glossar", "title": "Larynx", "tags": "Anatomie", "body": "Kehlkopf."}, {"cat": "glossar", "title": "Pulmo", "tags": "Anatomie", "body": "Lunge."}, {"cat": "glossar", "title": "Bronchus", "tags": "Anatomie", "body": "Ast der Luftwege nach der Luftröhre."}, {"cat": "glossar", "title": "Cor", "tags": "Anatomie", "body": "Herz."}, {"cat": "glossar", "title": "Sternum", "tags": "Anatomie", "body": "Brustbein."}, {"cat": "glossar", "title": "Klavikula", "tags": "Anatomie", "body": "Schlüsselbein."}, {"cat": "glossar", "title": "Skapula", "tags": "Anatomie", "body": "Schulterblatt."}, {"cat": "glossar", "title": "Humerus", "tags": "Anatomie", "body": "Oberarmknochen."}, {"cat": "glossar", "title": "Radius", "tags": "Anatomie", "body": "Speiche (Unterarmknochen auf der Daumenseite)."}, {"cat": "glossar", "title": "Ulna", "tags": "Anatomie", "body": "Elle (Unterarmknochen auf der Kleinfingerseite)."}, {"cat": "glossar", "title": "Os scaphoideum", "tags": "Anatomie", "body": "Kahnbein; Handwurzelknochen auf der Daumenseite, häufig gebrochen."}, {"cat": "glossar", "title": "Metakarpalia", "tags": "Anatomie", "body": "Mittelhandknochen."}, {"cat": "glossar", "title": "Phalangen", "tags": "Anatomie", "body": "Finger- bzw. Zehenglieder."}, {"cat": "glossar", "title": "Pelvis", "tags": "Anatomie", "body": "Becken."}, {"cat": "glossar", "title": "Os sacrum", "tags": "Anatomie", "body": "Kreuzbein."}, {"cat": "glossar", "title": "Os coccygis", "tags": "Anatomie", "body": "Steißbein."}, {"cat": "glossar", "title": "Symphyse", "tags": "Anatomie", "body": "Schambeinfuge; knorpelige Verbindung der beiden Schambeine."}, {"cat": "glossar", "title": "Acetabulum", "tags": "Anatomie", "body": "Hüftpfanne."}, {"cat": "glossar", "title": "Femur", "tags": "Anatomie", "body": "Oberschenkelknochen."}, {"cat": "glossar", "title": "Collum femoris", "tags": "Anatomie", "body": "Oberschenkelhals."}, {"cat": "glossar", "title": "Trochanter major", "tags": "Anatomie", "body": "Großer Rollhügel; tastbarer Knochenvorsprung am oberen Femur."}, {"cat": "glossar", "title": "Patella", "tags": "Anatomie", "body": "Kniescheibe."}, {"cat": "glossar", "title": "Menisken", "tags": "Anatomie", "body": "Halbmondförmige Knorpelscheiben im Kniegelenk (Innen- und Außenmeniskus)."}, {"cat": "glossar", "title": "Ligamentum cruciatum anterius (VKB)", "tags": "Anatomie", "body": "Vorderes Kreuzband des Kniegelenks."}, {"cat": "glossar", "title": "Tibia", "tags": "Anatomie", "body": "Schienbein."}, {"cat": "glossar", "title": "Fibula", "tags": "Anatomie", "body": "Wadenbein."}, {"cat": "glossar", "title": "Malleolus", "tags": "Anatomie", "body": "Knöchel (Innen- und Außenknöchel)."}, {"cat": "glossar", "title": "Talus", "tags": "Anatomie", "body": "Sprungbein."}, {"cat": "glossar", "title": "Kalkaneus", "tags": "Anatomie", "body": "Fersenbein."}, {"cat": "glossar", "title": "Achillessehne", "tags": "Anatomie", "body": "Sehne des Wadenmuskels am Fersenbein."}, {"cat": "glossar", "title": "Metatarsalia", "tags": "Anatomie", "body": "Mittelfußknochen."}, {"cat": "glossar", "title": "Vertebra", "tags": "Anatomie", "body": "Wirbel."}, {"cat": "glossar", "title": "Discus intervertebralis", "tags": "Anatomie", "body": "Bandscheibe."}, {"cat": "glossar", "title": "Lamina", "tags": "Anatomie", "body": "Wirbelbogenplatte; wird bei der Laminektomie entfernt."}, {"cat": "glossar", "title": "Spinalkanal", "tags": "Anatomie", "body": "Wirbelkanal, in dem das Rückenmark verläuft."}, {"cat": "glossar", "title": "Dura mater", "tags": "Anatomie", "body": "Harte Hirn- bzw. Rückenmarkshaut."}, {"cat": "glossar", "title": "Kortikalis", "tags": "Anatomie", "body": "Feste äußere Knochenschicht."}, {"cat": "glossar", "title": "Spongiosa", "tags": "Anatomie", "body": "Schwammartiges inneres Knochengewebe."}, {"cat": "glossar", "title": "Periost", "tags": "Anatomie", "body": "Knochenhaut."}, {"cat": "glossar", "title": "Epiphyse / Diaphyse", "tags": "Anatomie", "body": "Epiphyse = Gelenkende eines Röhrenknochens; Diaphyse = Knochenschaft."}, {"cat": "glossar", "title": "Metaphyse", "tags": "Anatomie", "body": "Übergangszone zwischen Schaft und Gelenkende eines Röhrenknochens."}, {"cat": "glossar", "title": "Markhöhle", "tags": "Anatomie", "body": "Hohlraum im Schaft der Röhrenknochen; hier wird z. B. ein Marknagel eingebracht."}, {"cat": "glossar", "title": "Plexus brachialis", "tags": "Anatomie", "body": "Armnervengeflecht; bei Überdehnung des Arms (Lagerung) gefährdet."}, {"cat": "glossar", "title": "Nervus ulnaris", "tags": "Anatomie", "body": "Ellennerv; verläuft am Ellenbogen oberflächlich („Musikantenknochen“) – lagerungsgefährdet."}, {"cat": "glossar", "title": "Nervus peroneus (fibularis)", "tags": "Anatomie", "body": "Wadenbeinnerv; verläuft am Fibulaköpfchen oberflächlich – in Steinschnittlage gefährdet (Fußheberschwäche)."}, {"cat": "glossar", "title": "Nervus ischiadicus", "tags": "Anatomie", "body": "Ischiasnerv; größter Nerv des Körpers, versorgt das Bein."}, {"cat": "glossar", "title": "Nervus femoralis", "tags": "Anatomie", "body": "Oberschenkelnerv; verläuft in der Leiste."}, {"cat": "glossar", "title": "Arteria femoralis", "tags": "Anatomie", "body": "Oberschenkelarterie in der Leiste; häufiger Zugang für Katheter."}, {"cat": "glossar", "title": "Vena cava", "tags": "Anatomie", "body": "Hohlvene (obere und untere), führt Blut zum rechten Vorhof."}, {"cat": "glossar", "title": "Vena saphena magna", "tags": "Anatomie", "body": "Große oberflächliche Beinvene; wird z. B. als Bypassmaterial entnommen."}, {"cat": "glossar", "title": "Arteria carotis", "tags": "Anatomie", "body": "Halsschlagader."}, {"cat": "glossar", "title": "Arteria radialis", "tags": "Anatomie", "body": "Speichenarterie; tastbarer Puls am Handgelenk, häufiger Ort für arterielle Kanülen."}, {"cat": "glossar", "title": "Lymphknoten", "tags": "Anatomie", "body": "Filterstationen der Lymphbahnen; werden bei Tumoroperationen oft mit entfernt."}, {"cat": "glossar", "title": "Leistenkanal", "tags": "Anatomie", "body": "Kanal in der Bauchwand oberhalb des Leistenbandes; Durchtrittsstelle des Samenstrangs bzw. Mutterbandes – Ort der Leistenhernie."}, {"cat": "glossar", "title": "Linea alba", "tags": "Anatomie", "body": "Sehnige Mittellinie der Bauchwand zwischen den geraden Bauchmuskeln."}, {"cat": "glossar", "title": "Musculus rectus abdominis", "tags": "Anatomie", "body": "Gerader Bauchmuskel."}, {"cat": "glossar", "title": "Bauchwand", "tags": "Anatomie", "body": "Schichten von außen: Haut, Subkutis, Faszie/Muskulatur bzw. Aponeurosen, Fascia transversalis, Peritoneum."}, {"cat": "glossar", "title": "Adhäsiolyse", "tags": "Chirurgie & Eingriffe", "body": "Operatives Lösen von Verwachsungen (Adhäsionen)."}, {"cat": "glossar", "title": "Amputation", "tags": "Chirurgie & Eingriffe", "body": "Abtrennung eines Körperteils, meist einer Gliedmaße."}, {"cat": "glossar", "title": "Anastomose", "tags": "Chirurgie & Eingriffe", "body": "Operativ hergestellte Verbindung zwischen zwei Hohlorganen oder Gefäßen (z. B. Darmanastomose)."}, {"cat": "glossar", "title": "Appendektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung des Wurmfortsatzes (Appendix vermiformis)."}, {"cat": "glossar", "title": "Arthrodese", "tags": "Chirurgie & Eingriffe", "body": "Operative Versteifung eines Gelenks."}, {"cat": "glossar", "title": "Arthroplastik", "tags": "Chirurgie & Eingriffe", "body": "Gelenkplastik; operative Wiederherstellung bzw. Ersatz eines Gelenks."}, {"cat": "glossar", "title": "Arthroskopie", "tags": "Chirurgie & Eingriffe", "body": "Gelenkspiegelung mit einer Optik über kleine Hautschnitte."}, {"cat": "glossar", "title": "Biopsie", "tags": "Chirurgie & Eingriffe", "body": "Entnahme einer Gewebeprobe zur feingeweblichen Untersuchung."}, {"cat": "glossar", "title": "Bypass", "tags": "Chirurgie & Eingriffe", "body": "Umgehung eines verengten oder verschlossenen Gefäßes bzw. Organabschnitts."}, {"cat": "glossar", "title": "Cholezystektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung der Gallenblase, meist laparoskopisch („Lap-Galle“)."}, {"cat": "glossar", "title": "Débridement", "tags": "Chirurgie & Eingriffe", "body": "Entfernung von abgestorbenem oder infiziertem Gewebe aus einer Wunde."}, {"cat": "glossar", "title": "Dekompression", "tags": "Chirurgie & Eingriffe", "body": "Druckentlastung, z. B. eines Nervs oder des Spinalkanals."}, {"cat": "glossar", "title": "Diagnostische Laparoskopie", "tags": "Chirurgie & Eingriffe", "body": "Bauchspiegelung zur Klärung einer unklaren Diagnose."}, {"cat": "glossar", "title": "Endoprothese", "tags": "Chirurgie & Eingriffe", "body": "Künstlicher Gelenkersatz im Körper, z. B. Hüft-TEP (Totalendoprothese) oder Knie-TEP."}, {"cat": "glossar", "title": "TEP", "tags": "Chirurgie & Eingriffe", "body": "Totalendoprothese: Ersatz beider Gelenkpartner (z. B. Pfanne und Kopf beim Hüftgelenk)."}, {"cat": "glossar", "title": "Hemiprothese", "tags": "Chirurgie & Eingriffe", "body": "Teilprothese, bei der nur ein Gelenkpartner ersetzt wird (z. B. Duokopfprothese bei Schenkelhalsfraktur)."}, {"cat": "glossar", "title": "Enterostomie", "tags": "Chirurgie & Eingriffe", "body": "Künstlicher Darmausgang (Stoma) an der Bauchwand, z. B. Ileostoma oder Kolostoma."}, {"cat": "glossar", "title": "Stoma", "tags": "Chirurgie & Eingriffe", "body": "Operativ angelegte Öffnung eines Hohlorgans an der Körperoberfläche, z. B. künstlicher Darmausgang."}, {"cat": "glossar", "title": "Ileostoma", "tags": "Chirurgie & Eingriffe", "body": "Künstlicher Ausgang des Dünndarms (Ileum) an der Bauchwand."}, {"cat": "glossar", "title": "Kolostoma", "tags": "Chirurgie & Eingriffe", "body": "Künstlicher Ausgang des Dickdarms an der Bauchwand."}, {"cat": "glossar", "title": "Exartikulation", "tags": "Chirurgie & Eingriffe", "body": "Amputation im Gelenk."}, {"cat": "glossar", "title": "Exstirpation", "tags": "Chirurgie & Eingriffe", "body": "Vollständige Entfernung eines Organs oder Tumors."}, {"cat": "glossar", "title": "Exzision", "tags": "Chirurgie & Eingriffe", "body": "Herausschneiden von Gewebe, z. B. eines Hauttumors."}, {"cat": "glossar", "title": "Explantation", "tags": "Chirurgie & Eingriffe", "body": "Entfernung eines Implantats bzw. Organentnahme."}, {"cat": "glossar", "title": "Implantation", "tags": "Chirurgie & Eingriffe", "body": "Einsetzen eines Implantats (z. B. Prothese, Schrittmacher, Netz)."}, {"cat": "glossar", "title": "Fasziotomie", "tags": "Chirurgie & Eingriffe", "body": "Spaltung einer Muskelfaszie, z. B. zur Druckentlastung beim Kompartmentsyndrom."}, {"cat": "glossar", "title": "Fundoplicatio", "tags": "Chirurgie & Eingriffe", "body": "Bildung einer Manschette aus dem Magenfundus um die untere Speiseröhre gegen Reflux."}, {"cat": "glossar", "title": "Gastrektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung des Magens."}, {"cat": "glossar", "title": "Hemikolektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung der rechten oder linken Hälfte des Dickdarms."}, {"cat": "glossar", "title": "Hernioplastik", "tags": "Chirurgie & Eingriffe", "body": "Operativer Verschluss einer Hernie, häufig mit Kunststoffnetz (z. B. TAPP, TEP, Lichtenstein)."}, {"cat": "glossar", "title": "TAPP", "tags": "Chirurgie & Eingriffe", "body": "Transabdominelle präperitoneale Hernioplastik: laparoskopische Leistenhernien-OP mit Netz durch die Bauchhöhle."}, {"cat": "glossar", "title": "Lichtenstein-Operation", "tags": "Chirurgie & Eingriffe", "body": "Offene Leistenhernien-OP mit Netzeinlage von vorne."}, {"cat": "glossar", "title": "Shouldice-Operation", "tags": "Chirurgie & Eingriffe", "body": "Offene Leistenhernien-OP ohne Netz durch Nahtdopplung der Hinterwand."}, {"cat": "glossar", "title": "Hysterektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung der Gebärmutter."}, {"cat": "glossar", "title": "Inzision", "tags": "Chirurgie & Eingriffe", "body": "Einschnitt mit dem Skalpell."}, {"cat": "glossar", "title": "Kürettage", "tags": "Chirurgie & Eingriffe", "body": "Ausschabung, z. B. der Gebärmutterschleimhaut."}, {"cat": "glossar", "title": "Laminektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung des Wirbelbogens zur Entlastung des Spinalkanals."}, {"cat": "glossar", "title": "Laparoskopie", "tags": "Chirurgie & Eingriffe", "body": "Bauchspiegelung: Eingriff im Bauchraum über kleine Schnitte mit Optik und Instrumenten (minimalinvasiv)."}, {"cat": "glossar", "title": "Laparotomie", "tags": "Chirurgie & Eingriffe", "body": "Operative Eröffnung der Bauchhöhle über einen größeren Schnitt."}, {"cat": "glossar", "title": "Ligatur", "tags": "Chirurgie & Eingriffe", "body": "Unterbindung eines Gefäßes oder Hohlorgans mit einem Faden."}, {"cat": "glossar", "title": "Lobektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung eines Lungenlappens (oder Schilddrüsenlappens)."}, {"cat": "glossar", "title": "Mastektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung der Brustdrüse."}, {"cat": "glossar", "title": "Minimalinvasive Chirurgie (MIC)", "tags": "Chirurgie & Eingriffe", "body": "Operationen über kleine Zugänge mit Kamera und Spezialinstrumenten (z. B. Laparoskopie, Arthroskopie)."}, {"cat": "glossar", "title": "Nephrektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung einer Niere."}, {"cat": "glossar", "title": "Neurolyse", "tags": "Chirurgie & Eingriffe", "body": "Operatives Befreien eines Nervs aus Verwachsungen oder Engstellen (z. B. Karpaltunnel)."}, {"cat": "glossar", "title": "Osteosynthese", "tags": "Chirurgie & Eingriffe", "body": "Operative Stabilisierung eines Knochenbruchs mit Implantaten wie Platten, Schrauben, Nägeln oder Drähten."}, {"cat": "glossar", "title": "Osteotomie", "tags": "Chirurgie & Eingriffe", "body": "Operatives Durchtrennen eines Knochens, z. B. zur Achskorrektur."}, {"cat": "glossar", "title": "Plastische Deckung", "tags": "Chirurgie & Eingriffe", "body": "Verschluss eines Defekts mit Haut- oder Gewebeverschiebung bzw. Transplantat."}, {"cat": "glossar", "title": "Punktion", "tags": "Chirurgie & Eingriffe", "body": "Einstich mit einer Nadel, z. B. zur Entnahme von Flüssigkeit oder zum Gefäßzugang."}, {"cat": "glossar", "title": "Reposition", "tags": "Chirurgie & Eingriffe", "body": "Wiedereinrichten eines gebrochenen Knochens oder ausgerenkten Gelenks in die richtige Stellung."}, {"cat": "glossar", "title": "Resektion", "tags": "Chirurgie & Eingriffe", "body": "Teilweise operative Entfernung eines Organs, z. B. Darmresektion."}, {"cat": "glossar", "title": "Rektumresektion", "tags": "Chirurgie & Eingriffe", "body": "Teilentfernung des Mastdarms, meist bei Rektumkarzinom."}, {"cat": "glossar", "title": "Revision", "tags": "Chirurgie & Eingriffe", "body": "Erneute operative Kontrolle bzw. Korrektur, z. B. bei Nachblutung oder Infekt."}, {"cat": "glossar", "title": "Second-Look-Operation", "tags": "Chirurgie & Eingriffe", "body": "Geplante Zweitoperation zur Kontrolle, z. B. der Darmdurchblutung."}, {"cat": "glossar", "title": "Sectio caesarea", "tags": "Chirurgie & Eingriffe", "body": "Kaiserschnitt."}, {"cat": "glossar", "title": "Sigmaresektion", "tags": "Chirurgie & Eingriffe", "body": "Entfernung des Sigmas, z. B. bei Divertikulitis oder Tumor."}, {"cat": "glossar", "title": "Splenektomie", "tags": "Chirurgie & Eingriffe", "body": "Entfernung der Milz."}, {"cat": "glossar", "title": "Strumektomie / Thyreoidektomie", "tags": "Chirurgie & Eingriffe", "body": "(Teil-)Entfernung der Schilddrüse."}, {"cat": "glossar", "title": "Thorakotomie", "tags": "Chirurgie & Eingriffe", "body": "Operative Eröffnung des Brustkorbs."}, {"cat": "glossar", "title": "Thorakoskopie (VATS)", "tags": "Chirurgie & Eingriffe", "body": "Spiegelung der Brusthöhle; VATS = videoassistierte thorakoskopische Chirurgie."}, {"cat": "glossar", "title": "Tracheotomie", "tags": "Chirurgie & Eingriffe", "body": "Luftröhrenschnitt zum Anlegen eines künstlichen Atemwegs."}, {"cat": "glossar", "title": "Transplantation", "tags": "Chirurgie & Eingriffe", "body": "Übertragung von Organen oder Gewebe."}, {"cat": "glossar", "title": "TUR-B / TUR-P", "tags": "Chirurgie & Eingriffe", "body": "Transurethrale Resektion von Blasengewebe (TUR-B) bzw. Prostatagewebe (TUR-P) über die Harnröhre."}, {"cat": "glossar", "title": "Varizen-OP (Stripping)", "tags": "Chirurgie & Eingriffe", "body": "Entfernung erweiterter Krampfadern, z. B. durch Herausziehen der Vene (Stripping)."}, {"cat": "glossar", "title": "Whipple-Operation", "tags": "Chirurgie & Eingriffe", "body": "Partielle Duodenopankreatektomie: Entfernung von Pankreaskopf, Zwölffingerdarm, Gallenblase und Teilen des Gallengangs (meist bei Tumoren)."}, {"cat": "glossar", "title": "Zugang", "tags": "Chirurgie & Eingriffe", "body": "Der Weg, über den das OP-Gebiet erreicht wird (z. B. Medianschnitt, Pfannenstielschnitt, Wechselschnitt)."}, {"cat": "glossar", "title": "Medianschnitt", "tags": "Chirurgie & Eingriffe", "body": "Längsschnitt in der Mittellinie des Bauches."}, {"cat": "glossar", "title": "Pfannenstiel-Schnitt", "tags": "Chirurgie & Eingriffe", "body": "Querer Unterbauchschnitt oberhalb der Schambeinfuge, z. B. bei Sectio."}, {"cat": "glossar", "title": "Rippenbogenrandschnitt", "tags": "Chirurgie & Eingriffe", "body": "Schräger Schnitt unterhalb des Rippenbogens, z. B. für Leber- oder Gallen-OP."}, {"cat": "glossar", "title": "Wechselschnitt", "tags": "Chirurgie & Eingriffe", "body": "Kleiner schräger Schnitt im rechten Unterbauch für die offene Appendektomie."}, {"cat": "glossar", "title": "Konversion", "tags": "Chirurgie & Eingriffe", "body": "Umstieg von einem minimalinvasiven auf einen offenen Eingriff während der OP."}, {"cat": "glossar", "title": "Abszess", "tags": "Diagnosen & Krankheitsbilder", "body": "Abgekapselte Eiteransammlung in einer neu entstandenen Gewebehöhle."}, {"cat": "glossar", "title": "Empyem", "tags": "Diagnosen & Krankheitsbilder", "body": "Eiteransammlung in einer vorgebildeten Körperhöhle (z. B. Gallenblase, Pleuraraum)."}, {"cat": "glossar", "title": "Phlegmone", "tags": "Diagnosen & Krankheitsbilder", "body": "Sich flächig im Gewebe ausbreitende eitrige Entzündung."}, {"cat": "glossar", "title": "Adhäsion", "tags": "Diagnosen & Krankheitsbilder", "body": "Verwachsung, z. B. nach früheren Bauchoperationen."}, {"cat": "glossar", "title": "Aneurysma", "tags": "Diagnosen & Krankheitsbilder", "body": "Krankhafte Aussackung einer Arterienwand (z. B. Bauchaortenaneurysma)."}, {"cat": "glossar", "title": "Appendizitis", "tags": "Diagnosen & Krankheitsbilder", "body": "Entzündung des Wurmfortsatzes."}, {"cat": "glossar", "title": "Arthrose", "tags": "Diagnosen & Krankheitsbilder", "body": "Verschleiß des Gelenkknorpels."}, {"cat": "glossar", "title": "Cholezystitis", "tags": "Diagnosen & Krankheitsbilder", "body": "Gallenblasenentzündung."}, {"cat": "glossar", "title": "Cholezystolithiasis", "tags": "Diagnosen & Krankheitsbilder", "body": "Gallensteine in der Gallenblase."}, {"cat": "glossar", "title": "Choledocholithiasis", "tags": "Diagnosen & Krankheitsbilder", "body": "Gallensteine im Hauptgallengang."}, {"cat": "glossar", "title": "Divertikel", "tags": "Diagnosen & Krankheitsbilder", "body": "Ausstülpung der Wand eines Hohlorgans, häufig im Dickdarm."}, {"cat": "glossar", "title": "Divertikulitis", "tags": "Diagnosen & Krankheitsbilder", "body": "Entzündung von Darmdivertikeln, meist im Sigma."}, {"cat": "glossar", "title": "Embolie", "tags": "Diagnosen & Krankheitsbilder", "body": "Verschluss eines Gefäßes durch verschlepptes Material (Blutgerinnsel, Luft, Fett)."}, {"cat": "glossar", "title": "Fistel", "tags": "Diagnosen & Krankheitsbilder", "body": "Unnatürliche, röhrenförmige Verbindung zwischen zwei Hohlorganen oder zwischen einem Organ und der Körperoberfläche."}, {"cat": "glossar", "title": "Fraktur", "tags": "Diagnosen & Krankheitsbilder", "body": "Knochenbruch."}, {"cat": "glossar", "title": "Gangrän", "tags": "Diagnosen & Krankheitsbilder", "body": "Absterben von Gewebe (Nekrose) mit Verfärbung, z. B. bei Durchblutungsstörung."}, {"cat": "glossar", "title": "Hämatom", "tags": "Diagnosen & Krankheitsbilder", "body": "Bluterguss; Blutansammlung im Gewebe."}, {"cat": "glossar", "title": "Hernie", "tags": "Diagnosen & Krankheitsbilder", "body": "Eingeweidebruch: Austritt von Bauchinhalt durch eine Lücke in der Bauchwand, z. B. Leistenhernie."}, {"cat": "glossar", "title": "Inkarzeration", "tags": "Diagnosen & Krankheitsbilder", "body": "Einklemmung, z. B. von Darm in einer Hernie – Notfall wegen Durchblutungsgefahr."}, {"cat": "glossar", "title": "Narbenhernie", "tags": "Diagnosen & Krankheitsbilder", "body": "Bauchwandbruch im Bereich einer früheren OP-Narbe."}, {"cat": "glossar", "title": "Hydrozele", "tags": "Diagnosen & Krankheitsbilder", "body": "Wasserbruch; Flüssigkeitsansammlung in der Hodenhülle."}, {"cat": "glossar", "title": "Ileus", "tags": "Diagnosen & Krankheitsbilder", "body": "Darmverschluss (mechanisch) oder Darmlähmung (paralytisch)."}, {"cat": "glossar", "title": "Ischämie", "tags": "Diagnosen & Krankheitsbilder", "body": "Mangeldurchblutung eines Gewebes."}, {"cat": "glossar", "title": "Infarkt", "tags": "Diagnosen & Krankheitsbilder", "body": "Absterben von Gewebe durch Unterbrechung der Durchblutung."}, {"cat": "glossar", "title": "Karzinom", "tags": "Diagnosen & Krankheitsbilder", "body": "Bösartiger Tumor, der vom Deckgewebe (Epithel) ausgeht."}, {"cat": "glossar", "title": "Sarkom", "tags": "Diagnosen & Krankheitsbilder", "body": "Bösartiger Tumor des Binde- und Stützgewebes."}, {"cat": "glossar", "title": "Metastase", "tags": "Diagnosen & Krankheitsbilder", "body": "Tochtergeschwulst eines bösartigen Tumors an anderer Stelle."}, {"cat": "glossar", "title": "Benigne / maligne", "tags": "Diagnosen & Krankheitsbilder", "body": "benigne = gutartig; maligne = bösartig."}, {"cat": "glossar", "title": "Kompartmentsyndrom", "tags": "Diagnosen & Krankheitsbilder", "body": "Druckanstieg in einer Muskelloge, der Muskeln und Nerven schädigt – Notfall, Therapie Fasziotomie."}, {"cat": "glossar", "title": "Lipom", "tags": "Diagnosen & Krankheitsbilder", "body": "Gutartige Fettgeschwulst."}, {"cat": "glossar", "title": "Luxation", "tags": "Diagnosen & Krankheitsbilder", "body": "Ausrenkung eines Gelenks."}, {"cat": "glossar", "title": "Meniskusläsion", "tags": "Diagnosen & Krankheitsbilder", "body": "Riss oder Schädigung eines Meniskus im Knie."}, {"cat": "glossar", "title": "Nekrose", "tags": "Diagnosen & Krankheitsbilder", "body": "Abgestorbenes Gewebe."}, {"cat": "glossar", "title": "Ödem", "tags": "Diagnosen & Krankheitsbilder", "body": "Wasseransammlung im Gewebe."}, {"cat": "glossar", "title": "Perforation", "tags": "Diagnosen & Krankheitsbilder", "body": "Durchbruch, z. B. eines Magengeschwürs oder des Darms."}, {"cat": "glossar", "title": "Peritonitis", "tags": "Diagnosen & Krankheitsbilder", "body": "Bauchfellentzündung."}, {"cat": "glossar", "title": "Pilonidalsinus", "tags": "Diagnosen & Krankheitsbilder", "body": "Steißbeinfistel; entzündliche Höhle mit Haaren in der Gesäßfalte."}, {"cat": "glossar", "title": "Pneumothorax", "tags": "Diagnosen & Krankheitsbilder", "body": "Luft im Pleuraspalt mit (teilweisem) Kollaps der Lunge."}, {"cat": "glossar", "title": "Hämatothorax", "tags": "Diagnosen & Krankheitsbilder", "body": "Blut im Pleuraspalt."}, {"cat": "glossar", "title": "Polytrauma", "tags": "Diagnosen & Krankheitsbilder", "body": "Gleichzeitige Verletzung mehrerer Körperregionen, von denen mindestens eine oder die Kombination lebensbedrohlich ist."}, {"cat": "glossar", "title": "Ruptur", "tags": "Diagnosen & Krankheitsbilder", "body": "Zerreißung, z. B. von Sehne, Milz oder Gefäß."}, {"cat": "glossar", "title": "Sepsis", "tags": "Diagnosen & Krankheitsbilder", "body": "Lebensbedrohliche Organfunktionsstörung durch eine fehlgesteuerte Reaktion des Körpers auf eine Infektion."}, {"cat": "glossar", "title": "Stenose", "tags": "Diagnosen & Krankheitsbilder", "body": "Verengung, z. B. eines Gefäßes oder Darmabschnitts."}, {"cat": "glossar", "title": "Struma", "tags": "Diagnosen & Krankheitsbilder", "body": "Vergrößerte Schilddrüse („Kropf“)."}, {"cat": "glossar", "title": "Thrombose", "tags": "Diagnosen & Krankheitsbilder", "body": "Bildung eines Blutgerinnsels in einem Gefäß, häufig in den tiefen Beinvenen."}, {"cat": "glossar", "title": "Tumor", "tags": "Diagnosen & Krankheitsbilder", "body": "Schwellung bzw. Geschwulst; gutartig oder bösartig."}, {"cat": "glossar", "title": "Ulkus", "tags": "Diagnosen & Krankheitsbilder", "body": "Geschwür, z. B. Magengeschwür (Ulcus ventriculi)."}, {"cat": "glossar", "title": "Varizen", "tags": "Diagnosen & Krankheitsbilder", "body": "Krampfadern."}, {"cat": "glossar", "title": "Volvulus", "tags": "Diagnosen & Krankheitsbilder", "body": "Verdrehung eines Darmabschnitts um seine Gefäßachse."}, {"cat": "glossar", "title": "Invagination", "tags": "Diagnosen & Krankheitsbilder", "body": "Einstülpung eines Darmabschnitts in den folgenden."}, {"cat": "glossar", "title": "Hydronephrose", "tags": "Diagnosen & Krankheitsbilder", "body": "Aufstau von Harn in der Niere."}, {"cat": "glossar", "title": "Myom", "tags": "Diagnosen & Krankheitsbilder", "body": "Gutartiger Muskelknoten der Gebärmutter."}, {"cat": "glossar", "title": "Extrauteringravidität (EUG)", "tags": "Diagnosen & Krankheitsbilder", "body": "Schwangerschaft außerhalb der Gebärmutter, meist im Eileiter – kann lebensbedrohlich bluten."}, {"cat": "glossar", "title": "Karpaltunnelsyndrom", "tags": "Diagnosen & Krankheitsbilder", "body": "Einengung des N. medianus im Handgelenk."}, {"cat": "glossar", "title": "Bandscheibenvorfall", "tags": "Diagnosen & Krankheitsbilder", "body": "Austritt von Bandscheibengewebe, das auf Nerven drücken kann (Prolaps)."}, {"cat": "glossar", "title": "Pseudarthrose", "tags": "Diagnosen & Krankheitsbilder", "body": "Ausbleibende Knochenheilung („Falschgelenk“) nach einem Bruch."}, {"cat": "glossar", "title": "Osteomyelitis", "tags": "Diagnosen & Krankheitsbilder", "body": "Knochenmarkentzündung bzw. Knocheninfektion."}, {"cat": "glossar", "title": "Hämorrhoiden", "tags": "Diagnosen & Krankheitsbilder", "body": "Vergrößerte Gefäßpolster im Analkanal."}, {"cat": "glossar", "title": "Analfissur", "tags": "Diagnosen & Krankheitsbilder", "body": "Schmerzhafter Einriss der Haut im Analkanal."}, {"cat": "glossar", "title": "Leistenhernie", "tags": "Diagnosen & Krankheitsbilder", "body": "Leistenbruch: direkte oder indirekte Hernie durch den Leistenkanal."}, {"cat": "glossar", "title": "Schenkelhalsfraktur", "tags": "Diagnosen & Krankheitsbilder", "body": "Bruch des Oberschenkelhalses, häufig bei älteren Menschen nach Sturz."}, {"cat": "glossar", "title": "Pertrochantäre Fraktur", "tags": "Diagnosen & Krankheitsbilder", "body": "Bruch durch die Rollhügelregion des Oberschenkels; Versorgung z. B. mit Gamma-Nagel/PFNA."}, {"cat": "glossar", "title": "Distale Radiusfraktur", "tags": "Diagnosen & Krankheitsbilder", "body": "Handgelenksnaher Speichenbruch; häufigster Bruch beim Erwachsenen."}, {"cat": "glossar", "title": "Sprunggelenksfraktur", "tags": "Diagnosen & Krankheitsbilder", "body": "Bruch am oberen Sprunggelenk, eingeteilt z. B. nach Weber A/B/C."}, {"cat": "glossar", "title": "Offene Fraktur", "tags": "Diagnosen & Krankheitsbilder", "body": "Bruch mit Verbindung zur Außenwelt über eine Weichteilwunde – hohe Infektionsgefahr."}, {"cat": "glossar", "title": "Allgemeinanästhesie", "tags": "Anästhesie & Notfall", "body": "Vollnarkose: Bewusstlosigkeit, Schmerzfreiheit und ggf. Muskelentspannung durch Medikamente."}, {"cat": "glossar", "title": "Regionalanästhesie", "tags": "Anästhesie & Notfall", "body": "Betäubung einer Körperregion bei erhaltenem Bewusstsein, z. B. Spinal- oder Plexusanästhesie."}, {"cat": "glossar", "title": "Lokalanästhesie", "tags": "Anästhesie & Notfall", "body": "Örtliche Betäubung eines kleinen Gebiets."}, {"cat": "glossar", "title": "Spinalanästhesie", "tags": "Anästhesie & Notfall", "body": "Einspritzen eines Lokalanästhetikums in den Liquorraum der Lendenwirbelsäule – betäubt die untere Körperhälfte."}, {"cat": "glossar", "title": "Periduralanästhesie (PDA)", "tags": "Anästhesie & Notfall", "body": "Lokalanästhetikum in den Raum außerhalb der harten Rückenmarkshaut (Epiduralraum), oft über einen Katheter."}, {"cat": "glossar", "title": "Plexusanästhesie", "tags": "Anästhesie & Notfall", "body": "Betäubung eines Nervengeflechts, z. B. des Plexus brachialis für Armoperationen."}, {"cat": "glossar", "title": "Analgosedierung", "tags": "Anästhesie & Notfall", "body": "Kombination aus Schmerzmittel und Beruhigungsmittel ohne volle Narkose."}, {"cat": "glossar", "title": "Narkoseeinleitung", "tags": "Anästhesie & Notfall", "body": "Beginn der Narkose bis zur Sicherung der Atemwege."}, {"cat": "glossar", "title": "Narkoseausleitung", "tags": "Anästhesie & Notfall", "body": "Beenden der Narkose bis zum Wiedererlangen von Schutzreflexen und Spontanatmung."}, {"cat": "glossar", "title": "Intubation", "tags": "Anästhesie & Notfall", "body": "Einführen eines Beatmungsschlauchs (Tubus) in die Luftröhre."}, {"cat": "glossar", "title": "Extubation", "tags": "Anästhesie & Notfall", "body": "Entfernen des Tubus nach der Narkose."}, {"cat": "glossar", "title": "Tubus", "tags": "Anästhesie & Notfall", "body": "Beatmungsschlauch, der bei der Intubationsnarkose in die Luftröhre eingeführt wird."}, {"cat": "glossar", "title": "Larynxmaske", "tags": "Anästhesie & Notfall", "body": "Supraglottischer Atemweg: Maske, die über dem Kehlkopfeingang liegt – Alternative zum Tubus."}, {"cat": "glossar", "title": "Doppellumentubus", "tags": "Anästhesie & Notfall", "body": "Tubus mit zwei Kanälen, mit dem eine Lunge getrennt beatmet werden kann (Thoraxchirurgie)."}, {"cat": "glossar", "title": "Relaxierung", "tags": "Anästhesie & Notfall", "body": "Muskelentspannung durch Medikamente (Muskelrelaxanzien)."}, {"cat": "glossar", "title": "Rapid Sequence Induction (RSI)", "tags": "Anästhesie & Notfall", "body": "Schnelle Narkoseeinleitung bei nicht nüchternen Patient*innen zum Schutz vor Aspiration."}, {"cat": "glossar", "title": "Aspiration", "tags": "Anästhesie & Notfall", "body": "Einatmen von Fremdmaterial (z. B. Mageninhalt) in die Lunge; auch: Ansaugen mit einer Spritze."}, {"cat": "glossar", "title": "Nüchternheit", "tags": "Anästhesie & Notfall", "body": "Vor geplanten Narkosen keine feste Nahrung für eine festgelegte Zeit (nach Leitlinie/Hausstandard) – schützt vor Aspiration."}, {"cat": "glossar", "title": "Prämedikation", "tags": "Anästhesie & Notfall", "body": "Aufklärung und medikamentöse Vorbereitung vor der Narkose."}, {"cat": "glossar", "title": "ASA-Klassifikation", "tags": "Anästhesie & Notfall", "body": "Einteilung des Narkoserisikos nach dem Gesundheitszustand (ASA I = gesund bis ASA VI = hirntot, Organspende)."}, {"cat": "glossar", "title": "Hypotonie", "tags": "Anästhesie & Notfall", "body": "Zu niedriger Blutdruck."}, {"cat": "glossar", "title": "Hypertonie", "tags": "Anästhesie & Notfall", "body": "Zu hoher Blutdruck."}, {"cat": "glossar", "title": "Tachykardie", "tags": "Anästhesie & Notfall", "body": "Zu schneller Herzschlag (beim Erwachsenen über 100/min)."}, {"cat": "glossar", "title": "Bradykardie", "tags": "Anästhesie & Notfall", "body": "Zu langsamer Herzschlag (beim Erwachsenen unter 60/min)."}, {"cat": "glossar", "title": "Hypothermie", "tags": "Anästhesie & Notfall", "body": "Unterkühlung (Körperkerntemperatur unter 36 °C); erhöht u. a. Blutungs- und Infektionsrisiko."}, {"cat": "glossar", "title": "Maligne Hyperthermie", "tags": "Anästhesie & Notfall", "body": "Seltene, lebensbedrohliche Reaktion auf bestimmte Narkosemittel mit starkem Temperatur- und Stoffwechselanstieg; Gegenmittel Dantrolen."}, {"cat": "glossar", "title": "Hypoxie", "tags": "Anästhesie & Notfall", "body": "Sauerstoffmangel im Gewebe."}, {"cat": "glossar", "title": "Sättigung (SpO₂)", "tags": "Anästhesie & Notfall", "body": "Sauerstoffsättigung des Blutes, gemessen mit dem Pulsoxymeter."}, {"cat": "glossar", "title": "Kapnometrie", "tags": "Anästhesie & Notfall", "body": "Messung des CO₂ in der Ausatemluft; bestätigt u. a. die richtige Tubuslage."}, {"cat": "glossar", "title": "Schock", "tags": "Anästhesie & Notfall", "body": "Lebensbedrohliches Kreislaufversagen mit Minderdurchblutung der Organe (z. B. hämorrhagischer Schock durch Blutverlust)."}, {"cat": "glossar", "title": "Reanimation", "tags": "Anästhesie & Notfall", "body": "Wiederbelebung (Herzdruckmassage, Beatmung, Defibrillation)."}, {"cat": "glossar", "title": "Defibrillation", "tags": "Anästhesie & Notfall", "body": "Stromstoß zur Beendigung von Kammerflimmern."}, {"cat": "glossar", "title": "Anaphylaxie", "tags": "Anästhesie & Notfall", "body": "Schwere allergische Allgemeinreaktion, z. B. auf Medikamente oder Latex."}, {"cat": "glossar", "title": "Laryngospasmus", "tags": "Anästhesie & Notfall", "body": "Krampfhafter Verschluss der Stimmritze, z. B. bei der Ausleitung."}, {"cat": "glossar", "title": "Arterielle Blutdruckmessung", "tags": "Anästhesie & Notfall", "body": "Kontinuierliche Messung über eine Kanüle in einer Arterie (meist A. radialis)."}, {"cat": "glossar", "title": "ZVK", "tags": "Anästhesie & Notfall", "body": "Zentraler Venenkatheter, dessen Spitze vor dem rechten Vorhof liegt (z. B. über V. jugularis interna)."}, {"cat": "glossar", "title": "Periphere Venenverweilkanüle (PVK)", "tags": "Anästhesie & Notfall", "body": "Kunststoffkanüle in einer oberflächlichen Vene für Infusionen und Medikamente."}, {"cat": "glossar", "title": "Blasenkatheter (DK)", "tags": "Anästhesie & Notfall", "body": "Dauerkatheter zur Harnableitung über die Harnröhre."}, {"cat": "glossar", "title": "Suprapubischer Katheter", "tags": "Anästhesie & Notfall", "body": "Blasenkatheter, der oberhalb der Schambeinfuge durch die Bauchdecke gelegt wird."}, {"cat": "glossar", "title": "Magensonde", "tags": "Anästhesie & Notfall", "body": "Schlauch durch Nase oder Mund in den Magen zur Entlastung oder Ernährung."}, {"cat": "glossar", "title": "Volumentherapie", "tags": "Anästhesie & Notfall", "body": "Ersatz von Flüssigkeit bzw. Blutverlust mit Infusionen."}, {"cat": "glossar", "title": "Erythrozytenkonzentrat (EK)", "tags": "Anästhesie & Notfall", "body": "Blutprodukt mit roten Blutkörperchen zur Transfusion."}, {"cat": "glossar", "title": "Bedside-Test", "tags": "Anästhesie & Notfall", "body": "Prüfung der Blutgruppe direkt vor einer Transfusion am Patientenbett (AB0-Identitätstest)."}, {"cat": "glossar", "title": "Cell Saver", "tags": "Anästhesie & Notfall", "body": "Maschinelle Autotransfusion: Wundblut wird gesammelt, gewaschen und zurückgegeben."}, {"cat": "glossar", "title": "Aufwachraum (AWR)", "tags": "Anästhesie & Notfall", "body": "Überwachungsbereich nach der Operation bis zur Verlegung auf Station."}, {"cat": "glossar", "title": "WHO-Checkliste", "tags": "Anästhesie & Notfall", "body": "Sicherheits-Checkliste für Operationen mit drei Zeitpunkten: vor der Einleitung (Sign In), vor dem Schnitt (Team-Time-Out), vor dem Verlassen des OP (Sign Out)."}, {"cat": "glossar", "title": "Team-Time-Out", "tags": "Anästhesie & Notfall", "body": "Kurze Sicherheitsabfrage des ganzen OP-Teams unmittelbar vor dem Hautschnitt (Teil der WHO-Checkliste): richtige Person, richtiger Eingriff, richtige Seite, besondere Risiken."}, {"cat": "glossar", "title": "Sign Out", "tags": "Anästhesie & Notfall", "body": "Abschluss der WHO-Checkliste vor dem Verlassen des OP-Saals: u. a. Zählkontrolle, Präparatbeschriftung, Besonderheiten für die Weiterbehandlung."}, {"cat": "glossar", "title": "Seitenmarkierung", "tags": "Anästhesie & Notfall", "body": "Markierung der zu operierenden Seite/Stelle vor dem Eingriff, um Verwechslungen zu vermeiden."}, {"cat": "glossar", "title": "Aseptik", "tags": "Hygiene & Sterilgut", "body": "Alle Maßnahmen, die verhindern, dass Keime in eine (Operations-)Wunde gelangen."}, {"cat": "glossar", "title": "Antiseptik", "tags": "Hygiene & Sterilgut", "body": "Maßnahmen zur Keimreduktion auf Haut, Schleimhaut oder Wunden (z. B. Hautdesinfektion)."}, {"cat": "glossar", "title": "Asepsis", "tags": "Hygiene & Sterilgut", "body": "Zustand der Keimfreiheit."}, {"cat": "glossar", "title": "Kontamination", "tags": "Hygiene & Sterilgut", "body": "Verunreinigung von sterilen Materialien, Flächen oder Wunden mit Keimen."}, {"cat": "glossar", "title": "Kreuzkontamination", "tags": "Hygiene & Sterilgut", "body": "Übertragung von Keimen von einem Patienten, Gegenstand oder Bereich auf einen anderen."}, {"cat": "glossar", "title": "Desinfektion", "tags": "Hygiene & Sterilgut", "body": "Gezielte Verminderung krankmachender Keime, sodass keine Infektion mehr ausgehen kann."}, {"cat": "glossar", "title": "Sterilisation", "tags": "Hygiene & Sterilgut", "body": "Verfahren, das Medizinprodukte frei von vermehrungsfähigen Mikroorganismen macht (z. B. Dampfsterilisation)."}, {"cat": "glossar", "title": "Dampfsterilisation", "tags": "Hygiene & Sterilgut", "body": "Sterilisation mit gesättigtem, gespanntem Wasserdampf, häufig bei 134 °C – Standardverfahren für Instrumente."}, {"cat": "glossar", "title": "Niedertemperatursterilisation", "tags": "Hygiene & Sterilgut", "body": "Verfahren für hitzeempfindliche Produkte, z. B. mit Wasserstoffperoxid-Plasma, Formaldehyd oder Ethylenoxid."}, {"cat": "glossar", "title": "Validierung", "tags": "Hygiene & Sterilgut", "body": "Nachweis, dass ein Aufbereitungsverfahren reproduzierbar das gewünschte Ergebnis erzielt."}, {"cat": "glossar", "title": "Chargendokumentation", "tags": "Hygiene & Sterilgut", "body": "Aufzeichnung, welche Sterilgutcharge bei welchem Patienten verwendet wurde – zur Rückverfolgbarkeit."}, {"cat": "glossar", "title": "Indikator", "tags": "Hygiene & Sterilgut", "body": "Anzeiger auf der Verpackung, der durch Farbumschlag zeigt, dass ein Sterilisationsprozess durchlaufen wurde."}, {"cat": "glossar", "title": "Bowie-Dick-Test", "tags": "Hygiene & Sterilgut", "body": "Täglicher Test, ob die Luft im Dampfsterilisator ausreichend entfernt wird und der Dampf eindringt."}, {"cat": "glossar", "title": "AEMP", "tags": "Hygiene & Sterilgut", "body": "Aufbereitungseinheit für Medizinprodukte (früher ZSVA – Zentrale Sterilgutversorgungsabteilung)."}, {"cat": "glossar", "title": "RDG", "tags": "Hygiene & Sterilgut", "body": "Reinigungs- und Desinfektionsgerät für die maschinelle Aufbereitung von Instrumenten."}, {"cat": "glossar", "title": "Medizinprodukt (MP)", "tags": "Hygiene & Sterilgut", "body": "Produkt für medizinische Zwecke, z. B. Instrumente, Implantate, Geräte. Einteilung für die Aufbereitung: unkritisch, semikritisch, kritisch (A/B/C)."}, {"cat": "glossar", "title": "Kritisches Medizinprodukt", "tags": "Hygiene & Sterilgut", "body": "Medizinprodukt, das Haut oder Schleimhaut durchdringt bzw. mit Blut in Kontakt kommt (z. B. OP-Instrumente) – muss steril sein."}, {"cat": "glossar", "title": "Einmalprodukt", "tags": "Hygiene & Sterilgut", "body": "Produkt nur zum einmaligen Gebrauch; darf nicht wiederaufbereitet werden (Symbol durchgestrichene 2)."}, {"cat": "glossar", "title": "Sterilbarriere", "tags": "Hygiene & Sterilgut", "body": "Verpackung, die das Eindringen von Keimen verhindert (z. B. Container, Klarsichtsterilisierverpackung, Vlies)."}, {"cat": "glossar", "title": "Sterilgutlagerung", "tags": "Hygiene & Sterilgut", "body": "Staubgeschützte, trockene Lagerung von Sterilgut; Lagerfristen nach Verpackungsart und Hausstandard."}, {"cat": "glossar", "title": "Chirurgische Händedesinfektion", "tags": "Hygiene & Sterilgut", "body": "Desinfektion von Händen und Unterarmen vor dem sterilen Arbeiten mit vorgegebener Einwirkzeit."}, {"cat": "glossar", "title": "Hygienische Händedesinfektion", "tags": "Hygiene & Sterilgut", "body": "Händedesinfektion im Alltag (z. B. nach den 5 Momenten der Händehygiene), Einwirkzeit meist 30 Sekunden."}, {"cat": "glossar", "title": "Steriles Abdecken", "tags": "Hygiene & Sterilgut", "body": "Abdecken des Patienten mit sterilen Tüchern, sodass nur das OP-Gebiet frei bleibt."}, {"cat": "glossar", "title": "Inzisionsfolie", "tags": "Hygiene & Sterilgut", "body": "Sterile, oft antimikrobielle Klebefolie, die auf die Haut geklebt und mit durchtrennt wird."}, {"cat": "glossar", "title": "Postoperative Wundinfektion (SSI)", "tags": "Hygiene & Sterilgut", "body": "Infektion im Bereich des OP-Gebiets innerhalb von 30 Tagen (bei Implantaten bis 90 Tage) nach der Operation."}, {"cat": "glossar", "title": "MRSA", "tags": "Hygiene & Sterilgut", "body": "Methicillin-resistenter Staphylococcus aureus; multiresistenter Erreger, der besondere Hygienemaßnahmen erfordert."}, {"cat": "glossar", "title": "MRGN", "tags": "Hygiene & Sterilgut", "body": "Multiresistente gramnegative Erreger (3MRGN, 4MRGN)."}, {"cat": "glossar", "title": "VRE", "tags": "Hygiene & Sterilgut", "body": "Vancomycin-resistente Enterokokken."}, {"cat": "glossar", "title": "Standardhygiene", "tags": "Hygiene & Sterilgut", "body": "Basismaßnahmen bei allen Patienten: Händehygiene, Schutzkleidung bei Bedarf, Flächendesinfektion, sichere Entsorgung."}, {"cat": "glossar", "title": "Schleuse", "tags": "Hygiene & Sterilgut", "body": "Übergangsbereich zwischen unreinem und reinem OP-Bereich (Personal-, Patienten- und Materialschleuse)."}, {"cat": "glossar", "title": "Laminar Airflow (TAV)", "tags": "Hygiene & Sterilgut", "body": "Turbulenzarme Verdrängungslüftung: keimarme Luft strömt gleichmäßig über das OP-Feld (z. B. bei Endoprothetik)."}, {"cat": "glossar", "title": "Kontaminierte Wunde", "tags": "Hygiene & Sterilgut", "body": "Wundklassifikation: sauber, sauber-kontaminiert, kontaminiert, septisch – beeinflusst Infektionsrisiko und Vorgehen."}, {"cat": "glossar", "title": "Septischer Eingriff", "tags": "Hygiene & Sterilgut", "body": "Operation in infiziertem Gebiet (z. B. Abszess); erfordert besondere organisatorische und hygienische Maßnahmen."}, {"cat": "glossar", "title": "Perioperative Antibiotikaprophylaxe", "tags": "Hygiene & Sterilgut", "body": "Einmalige Antibiotikagabe kurz vor dem Hautschnitt (meist 30–60 Minuten vorher) zur Vorbeugung von Wundinfektionen."}, {"cat": "glossar", "title": "Skalpell", "tags": "Instrumente & Material", "body": "Chirurgisches Messer mit Wechselklinge (z. B. Klinge 10, 11, 15, 20, 23)."}, {"cat": "glossar", "title": "Präparierschere", "tags": "Instrumente & Material", "body": "Schere zum Präparieren von Gewebe, z. B. Metzenbaum (fein) oder Mayo (kräftig)."}, {"cat": "glossar", "title": "Fadenschere", "tags": "Instrumente & Material", "body": "Schere zum Abschneiden von Fäden; nicht für Gewebe verwenden."}, {"cat": "glossar", "title": "Pinzette (chirurgisch / anatomisch)", "tags": "Instrumente & Material", "body": "Chirurgische Pinzette mit Zähnchen (fasst fest, für derbes Gewebe); anatomische Pinzette mit Riefen (schonend, für empfindliches Gewebe)."}, {"cat": "glossar", "title": "Klemme", "tags": "Instrumente & Material", "body": "Instrument zum Fassen und Abklemmen, z. B. Pean (ohne Zähne), Kocher (mit Zähnen an der Spitze), Overholt (gebogen, zum Präparieren und Unterbinden)."}, {"cat": "glossar", "title": "Péan-Klemme", "tags": "Instrumente & Material", "body": "Gefäßklemme mit Querriefen ohne Zähne."}, {"cat": "glossar", "title": "Kocher-Klemme", "tags": "Instrumente & Material", "body": "Klemme mit Querriefen und Zähnen an der Spitze für derbes Gewebe."}, {"cat": "glossar", "title": "Overholt-Klemme", "tags": "Instrumente & Material", "body": "Stark gebogene, feine Präparier- und Unterbindungsklemme."}, {"cat": "glossar", "title": "Nadelhalter", "tags": "Instrumente & Material", "body": "Instrument zum Halten der chirurgischen Nadel, z. B. nach Mayo-Hegar oder Mathieu."}, {"cat": "glossar", "title": "Haken", "tags": "Instrumente & Material", "body": "Instrument zum Aufhalten des Wundrandes, z. B. Langenbeck-, Roux-, Kocher- oder Fritsch-Haken."}, {"cat": "glossar", "title": "Wundspreizer", "tags": "Instrumente & Material", "body": "Selbsthaltender Sperrer zum Offenhalten der Wunde, z. B. Weitlaner, Rahmen nach Kirschner."}, {"cat": "glossar", "title": "Sperrer", "tags": "Instrumente & Material", "body": "Selbsthaltendes Instrument zum Auseinanderhalten von Wundrändern oder Rippen (z. B. Rippensperrer)."}, {"cat": "glossar", "title": "Tupferzange", "tags": "Instrumente & Material", "body": "Zange zum Halten von Tupfern, z. B. für die Hautdesinfektion."}, {"cat": "glossar", "title": "Tuchklemme", "tags": "Instrumente & Material", "body": "Klemme zum Befestigen der Abdecktücher."}, {"cat": "glossar", "title": "Sauger", "tags": "Instrumente & Material", "body": "Instrument zum Absaugen von Blut und Spülflüssigkeit, z. B. Yankauer- oder Poolsauger."}, {"cat": "glossar", "title": "Trokar", "tags": "Instrumente & Material", "body": "Hülse mit Einführhilfe, über die bei minimalinvasiven Eingriffen Optik und Instrumente in den Körper eingeführt werden."}, {"cat": "glossar", "title": "Veress-Nadel", "tags": "Instrumente & Material", "body": "Spezialnadel mit stumpfem Federmandrin zum Anlegen des Pneumoperitoneums."}, {"cat": "glossar", "title": "Optik", "tags": "Instrumente & Material", "body": "Stablinsensystem bei Endoskopie/Laparoskopie; Blickwinkel z. B. 0° oder 30°."}, {"cat": "glossar", "title": "Clip / Clipapplikator", "tags": "Instrumente & Material", "body": "Kleine Metall- oder Kunststoffklammern zum Verschließen von Gefäßen und Gängen, angebracht mit dem Clipapplikator."}, {"cat": "glossar", "title": "Klammernahtgerät (Stapler)", "tags": "Instrumente & Material", "body": "Gerät, das Gewebe gleichzeitig mit Klammerreihen verschließt und ggf. durchtrennt (linear, zirkulär)."}, {"cat": "glossar", "title": "Elektrode (HF)", "tags": "Instrumente & Material", "body": "Instrument der Hochfrequenzchirurgie zum Schneiden oder Koagulieren (z. B. Messer-, Kugelelektrode, bipolare Pinzette)."}, {"cat": "glossar", "title": "Neutralelektrode", "tags": "Instrumente & Material", "body": "Großflächige Klebeelektrode, über die bei monopolarer HF-Chirurgie der Strom zum Gerät zurückfließt."}, {"cat": "glossar", "title": "Bauchtuch", "tags": "Instrumente & Material", "body": "Großes Textil zum Abstopfen und Feuchthalten; mit Röntgenkontrastfaden, wird gezählt."}, {"cat": "glossar", "title": "Kompresse", "tags": "Instrumente & Material", "body": "Mullbinde/-tupfer zur Blutstillung und Wundversorgung; mit Röntgenkontrastfaden, wird gezählt."}, {"cat": "glossar", "title": "Tupfer / Präpariertupfer", "tags": "Instrumente & Material", "body": "Kleine Mullkugeln zum Abtupfen bzw. stumpfen Präparieren; werden gezählt."}, {"cat": "glossar", "title": "Redon-Drainage", "tags": "Instrumente & Material", "body": "Saugdrainage mit Unterdruckflasche zum Ableiten von Wundsekret aus Weichteilen."}, {"cat": "glossar", "title": "Robinson-Drainage", "tags": "Instrumente & Material", "body": "Schlauchdrainage mit geschlossenem Beutel, z. B. im Bauchraum."}, {"cat": "glossar", "title": "Thoraxdrainage", "tags": "Instrumente & Material", "body": "Drainage im Pleuraspalt zum Ableiten von Luft oder Flüssigkeit; meist mit Sog."}, {"cat": "glossar", "title": "Easy-Flow-Drainage", "tags": "Instrumente & Material", "body": "Flache Drainage ohne Sog, die Sekret über Kapillarwirkung ableitet."}, {"cat": "glossar", "title": "T-Drainage", "tags": "Instrumente & Material", "body": "T-förmige Drainage im Gallengang."}, {"cat": "glossar", "title": "Implantat", "tags": "Instrumente & Material", "body": "In den Körper eingebrachtes Medizinprodukt (z. B. Platte, Schraube, Prothese, Netz); wird mit Chargennummer dokumentiert."}, {"cat": "glossar", "title": "Kirschner-Draht (K-Draht)", "tags": "Instrumente & Material", "body": "Dünner Metalldraht zur Fixierung kleiner Knochenfragmente."}, {"cat": "glossar", "title": "Platte", "tags": "Instrumente & Material", "body": "Osteosynthese-Implantat, das mit Schrauben am Knochen befestigt wird (z. B. winkelstabile Platte)."}, {"cat": "glossar", "title": "Marknagel", "tags": "Instrumente & Material", "body": "Implantat, das in die Markhöhle eines Röhrenknochens eingeschlagen wird (z. B. Femur-, Tibianagel)."}, {"cat": "glossar", "title": "Gamma-Nagel / PFNA", "tags": "Instrumente & Material", "body": "Kurzer Marknagel mit Schenkelhalsschraube bzw. -klinge für Frakturen am oberen Femur."}, {"cat": "glossar", "title": "DHS", "tags": "Instrumente & Material", "body": "Dynamische Hüftschraube: Gleitschraube mit Platte für Schenkelhals- und pertrochantäre Frakturen."}, {"cat": "glossar", "title": "Zuggurtung", "tags": "Instrumente & Material", "body": "Osteosyntheseprinzip mit Drähten und Drahtschlinge, die Zugkräfte in Druck umwandeln (z. B. Olekranon, Patella)."}, {"cat": "glossar", "title": "Fixateur externe", "tags": "Instrumente & Material", "body": "Äußerer Spanner: Knochenstabilisierung mit Pins und einem Stabgerüst außerhalb der Haut."}, {"cat": "glossar", "title": "Bildwandler (C-Bogen)", "tags": "Instrumente & Material", "body": "Mobiles Röntgengerät zur Durchleuchtung im OP."}, {"cat": "glossar", "title": "Blutsperre", "tags": "Instrumente & Material", "body": "Aufblasbare Manschette an Arm oder Bein, die den Blutfluss für ein blutarmes OP-Feld unterbricht."}, {"cat": "glossar", "title": "Hämostyptikum", "tags": "Instrumente & Material", "body": "Blutstillendes Mittel, z. B. Kollagenvlies, oxidierte Cellulose, Fibrinkleber."}, {"cat": "glossar", "title": "Knochenwachs", "tags": "Instrumente & Material", "body": "Wachs zur Blutstillung an Knochenoberflächen."}, {"cat": "glossar", "title": "Knochenzement", "tags": "Instrumente & Material", "body": "Kunststoff (PMMA) zur Verankerung von Prothesen; wird im OP angemischt."}, {"cat": "glossar", "title": "Netz (Mesh)", "tags": "Instrumente & Material", "body": "Kunststoffnetz zur Verstärkung der Bauchwand bei Hernien-OP."}, {"cat": "glossar", "title": "Diathermie", "tags": "Instrumente & Material", "body": "Anderes Wort für Hochfrequenz- bzw. Elektrochirurgie."}, {"cat": "glossar", "title": "Ultraschallskalpell", "tags": "Instrumente & Material", "body": "Gerät, das mit Ultraschallschwingungen gleichzeitig schneidet und koaguliert."}, {"cat": "glossar", "title": "Gefäßversiegelung", "tags": "Instrumente & Material", "body": "Bipolare Geräte, die Gefäße durch Druck und Strom dauerhaft verschließen und durchtrennen."}, {"cat": "glossar", "title": "Instrumentiertisch", "tags": "Instrumente & Material", "body": "Steriler Tisch, auf dem die instrumentierende Person die Instrumente geordnet bereitlegt."}, {"cat": "glossar", "title": "Mayo-Tisch", "tags": "Instrumente & Material", "body": "Kleiner, höhenverstellbarer Instrumententisch über dem Patienten für die gerade benötigten Instrumente."}, {"cat": "glossar", "title": "Sieb", "tags": "Instrumente & Material", "body": "Zusammengestelltes Instrumentenset in einem Container bzw. Korb (z. B. Grundsieb)."}, {"cat": "glossar", "title": "Primäre Wundheilung", "tags": "Wunde & Naht", "body": "Heilung glatter, eng aneinanderliegender Wundränder mit schmaler Narbe (z. B. genähte OP-Wunde)."}, {"cat": "glossar", "title": "Sekundäre Wundheilung", "tags": "Wunde & Naht", "body": "Heilung offener oder infizierter Wunden über Granulationsgewebe; dauert länger, breitere Narbe."}, {"cat": "glossar", "title": "Granulationsgewebe", "tags": "Wunde & Naht", "body": "Neu gebildetes, gut durchblutetes Gewebe am Wundgrund bei der Wundheilung."}, {"cat": "glossar", "title": "Wunddehiszenz", "tags": "Wunde & Naht", "body": "Auseinanderweichen der Wundränder nach einer Naht."}, {"cat": "glossar", "title": "Platzbauch", "tags": "Wunde & Naht", "body": "Aufplatzen aller Schichten einer Bauchwandnaht – Notfall."}, {"cat": "glossar", "title": "Serom", "tags": "Wunde & Naht", "body": "Ansammlung von Wundflüssigkeit (Lymphe, Serum) in einem Hohlraum."}, {"cat": "glossar", "title": "Keloid", "tags": "Wunde & Naht", "body": "Überschießende, über die Wunde hinauswachsende Narbe."}, {"cat": "glossar", "title": "Einzelknopfnaht", "tags": "Wunde & Naht", "body": "Naht aus einzelnen, separat geknoteten Stichen."}, {"cat": "glossar", "title": "Fortlaufende Naht", "tags": "Wunde & Naht", "body": "Naht mit einem Faden in durchgehenden Stichen, nur am Anfang und Ende geknotet."}, {"cat": "glossar", "title": "Intrakutannaht", "tags": "Wunde & Naht", "body": "Fortlaufende Naht in der Lederhaut; kosmetisch günstig, oft resorbierbar."}, {"cat": "glossar", "title": "Rückstichnaht (Donati / Allgöwer)", "tags": "Wunde & Naht", "body": "Hautnähte mit Rückstich, die die Wundränder gut aneinanderbringen."}, {"cat": "glossar", "title": "Tabaksbeutelnaht", "tags": "Wunde & Naht", "body": "Kreisförmige Naht, die wie ein Beutel zugezogen wird (z. B. Appendixstumpf, Klammernahtgerät)."}, {"cat": "glossar", "title": "Durchstechungsligatur", "tags": "Wunde & Naht", "body": "Ligatur, bei der der Faden zusätzlich durch das Gewebe gestochen wird, damit er nicht abrutscht."}, {"cat": "glossar", "title": "Hautklammern", "tags": "Wunde & Naht", "body": "Metallklammern zum schnellen Hautverschluss, mit Klammerentferner zu entfernen."}, {"cat": "glossar", "title": "Gewebekleber", "tags": "Wunde & Naht", "body": "Hautkleber (z. B. Cyanacrylat) zum Verschluss kleiner, spannungsfreier Wunden."}, {"cat": "glossar", "title": "Steri-Strips", "tags": "Wunde & Naht", "body": "Wundnahtstreifen zur Adaption der Hautränder."}, {"cat": "glossar", "title": "Resorbierbar", "tags": "Wunde & Naht", "body": "Nahtmaterial, das im Körper abgebaut wird."}, {"cat": "glossar", "title": "Monofil / polyfil", "tags": "Wunde & Naht", "body": "Monofil = einzelner Faden; polyfil = geflochten bzw. gezwirnt aus vielen Fasern."}, {"cat": "glossar", "title": "USP", "tags": "Wunde & Naht", "body": "Angabe der Fadenstärke (z. B. 3-0); je mehr Nullen, desto dünner."}, {"cat": "glossar", "title": "Atraumatische Nadel", "tags": "Wunde & Naht", "body": "Nadel, bei der der Faden fest in das Nadelende eingearbeitet ist – kein Öhr, geringere Gewebeschädigung."}, {"cat": "glossar", "title": "Unterdruck-Wundtherapie (VAC)", "tags": "Wunde & Naht", "body": "Wundbehandlung mit Schwamm, Folie und Sog; fördert die Heilung großer oder infizierter Wunden."}, {"cat": "glossar", "title": "Verband", "tags": "Wunde & Naht", "body": "Abdeckung der Wunde zum Schutz vor Keimen; postoperativ meist steril und für eine festgelegte Zeit nicht zu öffnen."}, {"cat": "glossar", "title": "Fadenzug", "tags": "Wunde & Naht", "body": "Entfernen nicht resorbierbarer Hautfäden, je nach Region nach etwa 5–14 Tagen."}, {"cat": "glossar", "title": "Anamnese", "tags": "Untersuchung & Diagnostik", "body": "Krankengeschichte, durch Befragung erhoben."}, {"cat": "glossar", "title": "Befund", "tags": "Untersuchung & Diagnostik", "body": "Ergebnis einer Untersuchung."}, {"cat": "glossar", "title": "Diagnose", "tags": "Untersuchung & Diagnostik", "body": "Feststellung einer Krankheit."}, {"cat": "glossar", "title": "Differenzialdiagnose", "tags": "Untersuchung & Diagnostik", "body": "Andere Erkrankung mit ähnlichen Beschwerden, die abgegrenzt werden muss."}, {"cat": "glossar", "title": "Indikation", "tags": "Untersuchung & Diagnostik", "body": "Grund für eine bestimmte Maßnahme (z. B. OP-Indikation)."}, {"cat": "glossar", "title": "Kontraindikation", "tags": "Untersuchung & Diagnostik", "body": "Grund, der gegen eine Maßnahme spricht."}, {"cat": "glossar", "title": "Elektiv", "tags": "Untersuchung & Diagnostik", "body": "Geplant, nicht dringlich (z. B. elektive Operation)."}, {"cat": "glossar", "title": "Notfall-OP", "tags": "Untersuchung & Diagnostik", "body": "Dringliche Operation, die ohne Aufschub erfolgen muss."}, {"cat": "glossar", "title": "Prognose", "tags": "Untersuchung & Diagnostik", "body": "Vorhersage über den Krankheitsverlauf."}, {"cat": "glossar", "title": "Rezidiv", "tags": "Untersuchung & Diagnostik", "body": "Wiederauftreten einer Erkrankung (z. B. Rezidivhernie)."}, {"cat": "glossar", "title": "Komplikation", "tags": "Untersuchung & Diagnostik", "body": "Unerwünschte Folge einer Erkrankung oder Behandlung."}, {"cat": "glossar", "title": "Akut / chronisch", "tags": "Untersuchung & Diagnostik", "body": "akut = plötzlich, kurz andauernd; chronisch = langsam entstehend, lange anhaltend."}, {"cat": "glossar", "title": "Symptom", "tags": "Untersuchung & Diagnostik", "body": "Krankheitszeichen."}, {"cat": "glossar", "title": "Röntgen", "tags": "Untersuchung & Diagnostik", "body": "Bildgebung mit Röntgenstrahlen, z. B. zur Frakturdiagnostik."}, {"cat": "glossar", "title": "CT", "tags": "Untersuchung & Diagnostik", "body": "Computertomografie: Schnittbilder mit Röntgenstrahlen."}, {"cat": "glossar", "title": "MRT", "tags": "Untersuchung & Diagnostik", "body": "Magnetresonanztomografie: Schnittbilder mit Magnetfeld ohne Röntgenstrahlen – Metall/Implantate beachten."}, {"cat": "glossar", "title": "Sonografie", "tags": "Untersuchung & Diagnostik", "body": "Ultraschalluntersuchung."}, {"cat": "glossar", "title": "Endoskopie", "tags": "Untersuchung & Diagnostik", "body": "Spiegelung von Körperhöhlen oder Hohlorganen mit einem Endoskop."}, {"cat": "glossar", "title": "Gastroskopie", "tags": "Untersuchung & Diagnostik", "body": "Magenspiegelung."}, {"cat": "glossar", "title": "Koloskopie", "tags": "Untersuchung & Diagnostik", "body": "Darmspiegelung."}, {"cat": "glossar", "title": "Zystoskopie", "tags": "Untersuchung & Diagnostik", "body": "Blasenspiegelung."}, {"cat": "glossar", "title": "ERCP", "tags": "Untersuchung & Diagnostik", "body": "Endoskopisch-retrograde Cholangiopankreatikografie: Darstellung und Behandlung von Gallen- und Pankreasgängen über das Duodenum."}, {"cat": "glossar", "title": "Angiografie", "tags": "Untersuchung & Diagnostik", "body": "Röntgendarstellung von Blutgefäßen mit Kontrastmittel."}, {"cat": "glossar", "title": "Histologie", "tags": "Untersuchung & Diagnostik", "body": "Feingewebliche Untersuchung von Gewebe unter dem Mikroskop."}, {"cat": "glossar", "title": "Schnellschnitt", "tags": "Untersuchung & Diagnostik", "body": "Feingewebliche Untersuchung während der laufenden OP, Ergebnis nach wenigen Minuten – beeinflusst das weitere Vorgehen."}, {"cat": "glossar", "title": "Präparat", "tags": "Untersuchung & Diagnostik", "body": "Entnommenes Gewebe, das korrekt beschriftet zur Untersuchung (z. B. Pathologie) geschickt wird."}, {"cat": "glossar", "title": "Abstrich", "tags": "Untersuchung & Diagnostik", "body": "Entnahme von Material mit einem Tupfer zur mikrobiologischen Untersuchung."}, {"cat": "glossar", "title": "Blutgasanalyse (BGA)", "tags": "Untersuchung & Diagnostik", "body": "Messung von Sauerstoff, Kohlendioxid, pH-Wert und Elektrolyten im Blut."}, {"cat": "glossar", "title": "Hämoglobin (Hb)", "tags": "Untersuchung & Diagnostik", "body": "Roter Blutfarbstoff; der Wert zeigt u. a. Blutverlust an."}, {"cat": "glossar", "title": "Gerinnung (Quick/INR, PTT)", "tags": "Untersuchung & Diagnostik", "body": "Laborwerte zur Blutgerinnung; wichtig vor Operationen und unter Gerinnungshemmern."}, {"cat": "glossar", "title": "Vitalparameter", "tags": "Untersuchung & Diagnostik", "body": "Lebenswichtige Messwerte: Puls, Blutdruck, Atmung, Sauerstoffsättigung, Temperatur, Bewusstsein."}, {"cat": "glossar", "title": "AO-Klassifikation", "tags": "Unfallchirurgie & Orthopädie", "body": "Einteilung von Frakturen nach Lokalisation und Schweregrad (Arbeitsgemeinschaft für Osteosynthesefragen)."}, {"cat": "glossar", "title": "Dislokation", "tags": "Unfallchirurgie & Orthopädie", "body": "Verschiebung von Knochenfragmenten gegeneinander."}, {"cat": "glossar", "title": "Geschlossene Reposition", "tags": "Unfallchirurgie & Orthopädie", "body": "Einrichten eines Bruchs ohne Eröffnung der Haut."}, {"cat": "glossar", "title": "Offene Reposition", "tags": "Unfallchirurgie & Orthopädie", "body": "Einrichten eines Bruchs über einen operativen Zugang."}, {"cat": "glossar", "title": "ORIF", "tags": "Unfallchirurgie & Orthopädie", "body": "Open Reduction, Internal Fixation: offene Reposition und innere Fixation (z. B. mit Platte)."}, {"cat": "glossar", "title": "Winkelstabilität", "tags": "Unfallchirurgie & Orthopädie", "body": "Schrauben verriegeln sich in der Platte – stabil auch bei weichem Knochen (Osteoporose)."}, {"cat": "glossar", "title": "Spongiosaplastik", "tags": "Unfallchirurgie & Orthopädie", "body": "Auffüllen von Knochendefekten mit Spongiosa (z. B. vom Beckenkamm)."}, {"cat": "glossar", "title": "Ruhigstellung", "tags": "Unfallchirurgie & Orthopädie", "body": "Immobilisation, z. B. mit Gips, Schiene oder Orthese."}, {"cat": "glossar", "title": "Gips / Cast", "tags": "Unfallchirurgie & Orthopädie", "body": "Starrer Verband zur Ruhigstellung aus Gips oder Kunststoff."}, {"cat": "glossar", "title": "Orthese", "tags": "Unfallchirurgie & Orthopädie", "body": "Hilfsmittel zur Stabilisierung oder Führung eines Gelenks."}, {"cat": "glossar", "title": "Arthrolyse", "tags": "Unfallchirurgie & Orthopädie", "body": "Operative Lösung eines versteiften Gelenks."}, {"cat": "glossar", "title": "Bandnaht / Bandplastik", "tags": "Unfallchirurgie & Orthopädie", "body": "Naht bzw. Ersatz eines gerissenen Bandes, z. B. Kreuzbandplastik mit Sehnentransplantat."}, {"cat": "glossar", "title": "Arthroskopische Meniskusteilresektion", "tags": "Unfallchirurgie & Orthopädie", "body": "Entfernung eines eingerissenen Meniskusanteils über eine Gelenkspiegelung."}, {"cat": "glossar", "title": "Rotatorenmanschette", "tags": "Unfallchirurgie & Orthopädie", "body": "Muskel-Sehnen-Kappe des Schultergelenks; Risse werden häufig arthroskopisch genäht."}, {"cat": "glossar", "title": "Spondylodese", "tags": "Unfallchirurgie & Orthopädie", "body": "Operative Versteifung von Wirbelsäulenabschnitten, z. B. mit Schrauben und Stäben."}, {"cat": "glossar", "title": "Kyphoplastie", "tags": "Unfallchirurgie & Orthopädie", "body": "Aufrichtung und Stabilisierung eines eingebrochenen Wirbelkörpers mit Ballon und Knochenzement."}, {"cat": "glossar", "title": "Endoprothetik", "tags": "Unfallchirurgie & Orthopädie", "body": "Fachgebiet des künstlichen Gelenkersatzes."}, {"cat": "glossar", "title": "Zementiert / zementfrei", "tags": "Unfallchirurgie & Orthopädie", "body": "Prothesen werden mit Knochenzement verankert oder wachsen ohne Zement direkt am Knochen ein."}, {"cat": "glossar", "title": "Schockraum", "tags": "Unfallchirurgie & Orthopädie", "body": "Raum in der Notaufnahme zur Erstversorgung Schwerverletzter."}, {"cat": "glossar", "title": "Damage Control Surgery", "tags": "Unfallchirurgie & Orthopädie", "body": "Bei Schwerverletzten zunächst nur lebensrettende Maßnahmen (Blutstillung, Stabilisierung), endgültige Versorgung später."}, {"cat": "glossar", "title": "Hysteroskopie", "tags": "Gynäkologie & Urologie", "body": "Spiegelung der Gebärmutterhöhle."}, {"cat": "glossar", "title": "Konisation", "tags": "Gynäkologie & Urologie", "body": "Kegelförmige Gewebeentnahme am Gebärmutterhals."}, {"cat": "glossar", "title": "Adnexektomie", "tags": "Gynäkologie & Urologie", "body": "Entfernung von Eierstock und Eileiter."}, {"cat": "glossar", "title": "Salpingektomie", "tags": "Gynäkologie & Urologie", "body": "Entfernung des Eileiters."}, {"cat": "glossar", "title": "Vaginale Hysterektomie", "tags": "Gynäkologie & Urologie", "body": "Entfernung der Gebärmutter über die Scheide."}, {"cat": "glossar", "title": "Abrasio", "tags": "Gynäkologie & Urologie", "body": "Ausschabung der Gebärmutterschleimhaut."}, {"cat": "glossar", "title": "Episiotomie", "tags": "Gynäkologie & Urologie", "body": "Dammschnitt bei der Geburt."}, {"cat": "glossar", "title": "Prostatektomie", "tags": "Gynäkologie & Urologie", "body": "Entfernung der Prostata, z. B. radikal bei Prostatakarzinom (offen, laparoskopisch oder roboterassistiert)."}, {"cat": "glossar", "title": "Zystektomie", "tags": "Gynäkologie & Urologie", "body": "Entfernung der Harnblase."}, {"cat": "glossar", "title": "Ureterorenoskopie (URS)", "tags": "Gynäkologie & Urologie", "body": "Spiegelung von Harnleiter und Nierenbecken, z. B. zur Steinentfernung."}, {"cat": "glossar", "title": "Ureterschiene (DJ-Katheter)", "tags": "Gynäkologie & Urologie", "body": "Doppel-J-Katheter: Schiene vom Nierenbecken bis in die Blase, sichert den Harnabfluss."}, {"cat": "glossar", "title": "Nephrostomie", "tags": "Gynäkologie & Urologie", "body": "Katheter durch die Haut direkt ins Nierenbecken zur Harnableitung."}, {"cat": "glossar", "title": "Orchiektomie", "tags": "Gynäkologie & Urologie", "body": "Entfernung eines Hodens."}, {"cat": "glossar", "title": "Zirkumzision", "tags": "Gynäkologie & Urologie", "body": "Beschneidung; Entfernung der Vorhaut."}, {"cat": "glossar", "title": "Spülflüssigkeit (TUR)", "tags": "Gynäkologie & Urologie", "body": "Bei transurethralen Eingriffen verwendete Spüllösung; Menge und Einschwemmung werden überwacht (TUR-Syndrom)."}, {"cat": "glossar", "title": "Roboterassistierte Chirurgie", "tags": "Gynäkologie & Urologie", "body": "Minimalinvasive Operation, bei der die Instrumente über ein Robotersystem von einer Konsole aus gesteuert werden."}, {"cat": "glossar", "title": "Antibiotikum", "tags": "Pharmakologie & Allgemeines", "body": "Medikament gegen Bakterien."}, {"cat": "glossar", "title": "Analgetikum", "tags": "Pharmakologie & Allgemeines", "body": "Schmerzmittel."}, {"cat": "glossar", "title": "Antikoagulation", "tags": "Pharmakologie & Allgemeines", "body": "Hemmung der Blutgerinnung durch Medikamente (z. B. Heparin) – erhöht Blutungsrisiko bei OPs."}, {"cat": "glossar", "title": "Thromboseprophylaxe", "tags": "Pharmakologie & Allgemeines", "body": "Maßnahmen gegen Thrombosen: Medikamente (z. B. Heparin), Kompressionsstrümpfe, frühe Mobilisation."}, {"cat": "glossar", "title": "Heparin", "tags": "Pharmakologie & Allgemeines", "body": "Gerinnungshemmendes Medikament; z. B. zur Thromboseprophylaxe oder in der Gefäßchirurgie (Spülung, vor dem Abklemmen)."}, {"cat": "glossar", "title": "Lokalanästhetikum", "tags": "Pharmakologie & Allgemeines", "body": "Örtliches Betäubungsmittel, z. B. Lidocain, Ropivacain."}, {"cat": "glossar", "title": "Adrenalin-Zusatz", "tags": "Pharmakologie & Allgemeines", "body": "Zusatz zu Lokalanästhetika, der Gefäße verengt – weniger Blutung, längere Wirkung; nicht an Endstrombahnen (z. B. Finger nach Hausstandard)."}, {"cat": "glossar", "title": "Vasokonstriktion / Vasodilatation", "tags": "Pharmakologie & Allgemeines", "body": "Engstellung bzw. Weitstellung von Blutgefäßen."}, {"cat": "glossar", "title": "Kontrastmittel", "tags": "Pharmakologie & Allgemeines", "body": "Substanz, die Strukturen in der Bildgebung sichtbar macht; Allergien und Nierenfunktion beachten."}, {"cat": "glossar", "title": "Infusion", "tags": "Pharmakologie & Allgemeines", "body": "Zufuhr größerer Flüssigkeitsmengen in ein Gefäß, meist venös."}, {"cat": "glossar", "title": "Kristalloide Lösung", "tags": "Pharmakologie & Allgemeines", "body": "Infusionslösung mit Elektrolyten (z. B. Ringer-Lösung, NaCl 0,9 %)."}, {"cat": "glossar", "title": "Isotonisch", "tags": "Pharmakologie & Allgemeines", "body": "Mit dem gleichen osmotischen Druck wie Blut (z. B. NaCl 0,9 %)."}, {"cat": "glossar", "title": "Iatrogen", "tags": "Pharmakologie & Allgemeines", "body": "Durch ärztliche bzw. medizinische Maßnahmen verursacht."}, {"cat": "glossar", "title": "Idiopathisch", "tags": "Pharmakologie & Allgemeines", "body": "Ohne erkennbare Ursache."}, {"cat": "glossar", "title": "Inzidenz", "tags": "Pharmakologie & Allgemeines", "body": "Anzahl der Neuerkrankungen in einem Zeitraum."}, {"cat": "glossar", "title": "Mortalität / Morbidität", "tags": "Pharmakologie & Allgemeines", "body": "Mortalität = Sterblichkeit; Morbidität = Krankheitshäufigkeit."}, {"cat": "glossar", "title": "Letalität", "tags": "Pharmakologie & Allgemeines", "body": "Anteil der Erkrankten, die an einer Krankheit sterben."}, {"cat": "glossar", "title": "Mobilisation", "tags": "Pharmakologie & Allgemeines", "body": "Wiederherstellen der Bewegung nach OP oder Krankheit, z. B. erstes Aufstehen."}, {"cat": "glossar", "title": "Fast Track (ERAS)", "tags": "Pharmakologie & Allgemeines", "body": "Behandlungskonzept für schnellere Erholung nach Operationen (kurze Nüchternheit, frühe Mobilisation und Ernährung, gezielte Schmerztherapie)."}, {"cat": "glossar", "title": "Patientenverfügung", "tags": "Pharmakologie & Allgemeines", "body": "Schriftliche Festlegung, welche Behandlungen jemand im Fall der Entscheidungsunfähigkeit wünscht oder ablehnt."}, {"cat": "glossar", "title": "Aufklärung", "tags": "Pharmakologie & Allgemeines", "body": "Ärztliches Gespräch über Eingriff, Risiken und Alternativen; Voraussetzung für die Einwilligung."}, {"cat": "glossar", "title": "Einwilligung", "tags": "Pharmakologie & Allgemeines", "body": "Zustimmung des Patienten zum Eingriff nach Aufklärung – ohne sie ist eine OP rechtlich eine Körperverletzung."}, {"cat": "glossar", "title": "Schweigepflicht", "tags": "Pharmakologie & Allgemeines", "body": "Pflicht aller Mitarbeitenden, Informationen über Patienten nicht weiterzugeben."}, {"cat": "glossar", "title": "Delegation", "tags": "Pharmakologie & Allgemeines", "body": "Übertragung ärztlicher Tätigkeiten an Fachpersonal; Anordnungsverantwortung ärztlich, Durchführungsverantwortung beim Ausführenden."}, {"cat": "glossar", "title": "Medizinproduktegesetz / MPDG", "tags": "Pharmakologie & Allgemeines", "body": "Rechtliche Grundlage für Medizinprodukte (Anwendung nur nach Einweisung, Meldung von Vorkommnissen)."}, {"cat": "glossar", "title": "Strahlenschutz", "tags": "Pharmakologie & Allgemeines", "body": "Schutzmaßnahmen bei Röntgen im OP: Abstand, Bleischürze, Schilddrüsenschutz, Dosimeter, kurze Durchleuchtungszeit."}, {"cat": "glossar", "title": "Situs", "tags": "Pharmakologie & Allgemeines", "body": "Das freigelegte Operationsgebiet bzw. die Lage der Organe darin."}, {"cat": "glossar", "title": "Springer*in", "tags": "Pharmakologie & Allgemeines", "body": "Unsteril arbeitende Person im OP-Saal, die anreicht, dokumentiert und das sterile Team unterstützt."}, {"cat": "glossar", "title": "Instrumentierende*r", "tags": "Pharmakologie & Allgemeines", "body": "Steril arbeitende Person, die die Instrumente vorbereitet, anreicht und für die Zählkontrolle mitverantwortlich ist."}, {"cat": "glossar", "title": "Operateur*in", "tags": "Pharmakologie & Allgemeines", "body": "Ärztin bzw. Arzt, die/der die Operation durchführt."}, {"cat": "glossar", "title": "Assistenz", "tags": "Pharmakologie & Allgemeines", "body": "Ärztliche bzw. fachliche Unterstützung der Operateurin/des Operateurs am Tisch."}, {"cat": "glossar", "title": "Schnitt-Naht-Zeit", "tags": "Pharmakologie & Allgemeines", "body": "Dauer vom Hautschnitt bis zum Ende der Hautnaht."}, {"cat": "glossar", "title": "Wechselzeit", "tags": "Pharmakologie & Allgemeines", "body": "Zeit zwischen zwei Operationen im selben Saal (Ausschleusen, Aufbereiten, nächster Patient)."}, {"cat": "glossar", "title": "Drainage", "tags": "Instrumente & Material", "body": "Ableitung von Flüssigkeit (Blut, Sekret, Luft) aus dem Körper über einen Schlauch, z. B. Redon- oder Robinsondrainage."}, {"cat": "glossar", "title": "Hämostase", "tags": "Chirurgie & Eingriffe", "body": "Blutstillung – körpereigen oder operativ (z. B. Ligatur, Koagulation, Clips)."}, {"cat": "glossar", "title": "Pneumoperitoneum", "tags": "Chirurgie & Eingriffe", "body": "Mit Gas (meist CO₂) gefüllte Bauchhöhle – schafft Platz und Sicht bei der Laparoskopie."}, {"cat": "glossar", "title": "Koagulation", "tags": "Chirurgie & Eingriffe", "body": "Gerinnung; in der Chirurgie das Verschließen von Gefäßen durch Hitze (HF-Strom)."}]
WIKI_SEED_JSON;
function wiki_version(): string { $r = q1('SELECT COUNT(*) n, MAX(updated) u, MAX(created) c FROM wiki'); return substr(md5(($r['n'] ?? 0) . '|' . ($r['u'] ?? '') . '|' . ($r['c'] ?? '')), 0, 12); }
function wiki_rows(): array { return array_map(fn($r) => ['id' => $r['id'], 'cat' => $r['cat'], 'title' => $r['title'], 'body' => $r['body'], 'tags' => $r['tags'], 'seed' => (bool)$r['seed'], 'sk' => (string)($r['seed'] ?? ''), 'by' => $r['created_by'] ?: '', 'date' => $r['created'], 'updBy' => $r['updated_by'] ?: '', 'upd' => $r['updated'] ?: ''], qa('SELECT * FROM wiki ORDER BY cat, title COLLATE NOCASE')); }
function wiki_upsert(array $list, string $pre, string $t): void {
  foreach ($list as $i => $w) {
    $ex = q1('SELECT * FROM wiki WHERE cat = ? AND lower(title) = lower(?)', [$w['cat'], $w['title']]);
    if ($ex) {   // unverändertes Grundwissen aktualisieren, bearbeitete Einträge inhaltlich in Ruhe lassen, eigene Einträge der Azubis nie anfassen
      if ($ex['seed'] === null) continue;
      if ($ex['updated_by'] === null) q('UPDATE wiki SET body = ?, tags = ?, seed = ?, updated = ? WHERE id = ?', [$w['body'], $w['tags'] ?? '', $pre . $i, $t, $ex['id']]);
      else q('UPDATE wiki SET seed = ?, tags = ? WHERE id = ?', [$pre . $i, $w['tags'] ?? '', $ex['id']]);
      continue;
    }
    q('INSERT INTO wiki (id, cat, title, body, tags, seed, created_by, created, updated_by, updated) VALUES (?,?,?,?,?,?,?,?,?,?)', [nid(), $w['cat'], $w['title'], $w['body'], $w['tags'] ?? '', $pre . $i, null, $t, null, $t]);
  }
}
function wiki_seed(): void {
  $lv = (int)get_setting('wiki_seed', 0); if ($lv >= 3) return;
  $t = now_iso(); db()->beginTransaction();
  if ($lv < 1) foreach (json_decode(WIKI_SEED, true) ?: [] as $i => $w) q('INSERT INTO wiki (id, cat, title, body, tags, seed, created_by, created, updated_by, updated) VALUES (?,?,?,?,?,?,?,?,?,?)', [nid(), $w['cat'], $w['title'], $w['body'], $w['tags'] ?? '', 's' . $i, null, $t, null, $t]);
  if ($lv < 2) {   /* v55: alle gängigen OP-Lagerungen */
    q("DELETE FROM wiki WHERE cat = 'lagerung' AND title = ? AND updated_by IS NULL AND seed IS NOT NULL", ['Beach-Chair, Trendelenburg & Co.']);
    wiki_upsert(json_decode(WIKI_SEED2, true) ?: [], 'l', $t);
  }
  if ($lv < 3) wiki_upsert(json_decode(WIKI_SEED3, true) ?: [], 'g', $t);   /* v56: über 600 Fachbegriffe mit Kategorien */
  db()->commit(); set_setting('wiki_seed', 3);
}
function user_name(?string $id): string { if (!$id) return ''; $r = q1('SELECT name FROM users WHERE id = ?', [$id]); return $r['name'] ?? ''; }
function is_space(array $t): bool { return pm() && !empty($t['parent_id']); }
/* Ziel einer Reaktion/eines Kommentars prüfen: p:Beitrag (Teammitglied), k:Kudos, q:Frage, a:Antwort */
function social_target(array $u, string $target): string {
  if (!preg_match('/^([pkqa]):([0-9a-f]{16})$/', $target, $m)) fail('Ungültiges Ziel.');
  if ($m[1] === 'p') { $p = q1('SELECT team_id FROM posts WHERE id = ?', [$m[2]]); if (!$p) fail('Beitrag nicht gefunden.', 404); need_team_access($u, $p['team_id']); }
  elseif ($m[1] === 'k') { if (!q1('SELECT 1 FROM kudos WHERE id = ?', [$m[2]])) fail('Nicht gefunden.', 404); }
  elseif ($m[1] === 'q') { if (!q1('SELECT 1 FROM qa_q WHERE id = ?', [$m[2]])) fail('Frage nicht gefunden.', 404); }
  else { if (!q1('SELECT 1 FROM qa_a WHERE id = ?', [$m[2]])) fail('Antwort nicht gefunden.', 404); }
  return $target;
}
function reacts_for(array $targets): array {
  $o = []; if (!$targets) return $o;
  foreach (array_chunk($targets, 400) as $ch) foreach (qa('SELECT target, user_id, emoji FROM reactions WHERE target IN (' . inq($ch) . ') ORDER BY at', $ch) as $r) $o[$r['target']][$r['emoji']][] = $r['user_id'];
  return $o;
}
function comments_for(array $targets): array {
  $o = []; if (!$targets) return $o;
  foreach (array_chunk($targets, 400) as $ch) foreach (qa('SELECT * FROM comments WHERE target IN (' . inq($ch) . ') ORDER BY created', $ch) as $r) $o[$r['target']][] = ['id' => $r['id'], 'userId' => $r['user_id'], 'text' => $r['text'], 'date' => $r['created']];
  return $o;
}
function social_snapshot(array $me): array {
  $k = qa('SELECT * FROM kudos ORDER BY created DESC LIMIT 300');
  $qs = qa('SELECT * FROM qa_q ORDER BY created DESC LIMIT 300'); $qids = array_column($qs, 'id');
  $as = $qids ? qa('SELECT * FROM qa_a WHERE q_id IN (' . inq($qids) . ') ORDER BY created', $qids) : [];
  $re = reacts_for(array_merge(array_map(fn($r) => 'k:' . $r['id'], $k), array_map(fn($r) => 'q:' . $r['id'], $qs), array_map(fn($r) => 'a:' . $r['id'], $as)));
  $ans = []; foreach ($as as $a) $ans[$a['q_id']][] = ['id' => $a['id'], 'authorId' => $a['author_id'], 'body' => $a['body'], 'date' => $a['created'], 'reacts' => (object)($re['a:' . $a['id']] ?? [])];
  return [
    'kudos' => array_map(fn($r) => ['id' => $r['id'], 'from' => $r['from_id'], 'to' => $r['to_id'], 'tag' => $r['tag'], 'text' => $r['text'], 'date' => $r['created'], 'reacts' => (object)($re['k:' . $r['id']] ?? [])], $k),
    'qa' => array_map(fn($r) => ['id' => $r['id'], 'authorId' => $r['author_id'], 'title' => $r['title'], 'body' => $r['body'], 'tag' => $r['tag'], 'solved' => $r['solved'] ?: '', 'date' => $r['created'], 'reacts' => (object)($re['q:' . $r['id']] ?? []), 'answers' => $ans[$r['id']] ?? []], $qs),
  ];
}
const USER_FUNCS = ['ks', 'kasse'];
/* v51: Profil (Handy, Status, Freigaben) – Noten und Fehlzeiten werden NIE geteilt */
const SHARE_KEYS = ['einsatz' => true, 'phone' => true, 'photo' => true, 'status' => true, 'employer' => false, 'email' => false];
const STATUS_OPTS = ['', 'schule', 'einsatz', 'op', 'frei', 'urlaub', 'lernen', 'beschaeftigt'];
const DASH_TILES = ['theory', 'practical', 'absence', 'messages', 'teams', 'students', 'lessons', 'today', 'news', 'events', 'tasks', 'instday', 'einsatz', 'kasse', 'mates', 'visit', 'quick', 'books', 'status', 'kudos', 'wort', 'fristen', 'kalender', 'warn_abs', 'sick', 'einsaetze', 'kapazitaet', 'konflikte', 'sollist', 'bewerber', 'ordner', 'ampel', 'pa_plan'];
function profile_of(array $r): array {
  $p = json_decode((string)($r['profile'] ?? '{}'), true) ?: []; $sh = [];
  foreach (SHARE_KEYS as $k => $d) $sh[$k] = isset($p['share']) && is_array($p['share']) && array_key_exists($k, $p['share']) ? (bool)$p['share'][$k] : $d;
  return ['phone' => (string)($p['phone'] ?? ''), 'status' => (string)($p['status'] ?? ''), 'statusText' => (string)($p['statusText'] ?? ''), 'statusAt' => (string)($p['statusAt'] ?? ''), 'share' => $sh];
}
function photo_hidden(array $r, array $me): bool {
  if ($r['id'] === $me['id'] || $r['role'] !== 'schueler' || $me['role'] !== 'schueler') return false;
  return !profile_of($r)['share']['photo'];
}
function cur_placement(string $sid): ?array {
  $t = date('Y-m-d'); $best = null; $next = null;
  foreach (qa("SELECT data FROM records WHERE kind = 'placement' AND owner = ?", [$sid]) as $r) {
    $d = json_decode($r['data'], true) ?: []; $f = (string)($d['from'] ?? ''); $to = (string)($d['to'] ?? '');
    if ($f === '' || $to === '' || ($d['status'] ?? '') === 'storniert') continue;
    if ($f <= $t && $to >= $t) { $best = $d; break; }
    if ($f > $t && (!$next || $f < $next['from'])) $next = $d;
  }
  $d = $best ?: $next; if (!$d) return null;
  $an = (string)($d['area'] ?? ''); foreach (program_of_student($sid)['areas'] as $a) if (($a['k'] ?? '') === $an) { $an = $a['n']; break; }
  if (!empty($d['wpChoice'])) $an .= ' – ' . $d['wpChoice'];
  $fac = ''; if (!empty($d['facilityId'])) { $fr = q1("SELECT data FROM records WHERE kind = 'facility' AND id = ?", [$d['facilityId']]); if ($fr) $fac = (string)((json_decode($fr['data'], true) ?: [])['name'] ?? ''); }
  return ['area' => $an, 'facility' => $fac, 'from' => $d['from'], 'to' => $d['to'], 'now' => (bool)$best];
}
function peers_for(array $me): array {
  $o = [];
  foreach (qa("SELECT * FROM users WHERE role = 'schueler' AND active = 1 AND id <> ?", [$me['id']]) as $r) {
    $p = profile_of($r); $sh = $p['share']; $x = ['share' => array_keys(array_filter($sh))];
    if ($sh['phone'] && $p['phone'] !== '') $x['phone'] = $p['phone'];
    if ($sh['status'] && ($p['status'] !== '' || $p['statusText'] !== '')) { $x['status'] = $p['status']; $x['statusText'] = $p['statusText']; $x['statusAt'] = $p['statusAt']; }
    if ($sh['einsatz']) { $c = cur_placement($r['id']); if ($c) $x['einsatz'] = $c; }
    if ($sh['employer']) { $m = json_decode((string)($r['folder_meta'] ?? '{}'), true) ?: []; if (!empty($m['employer'])) { $fr = q1("SELECT data FROM records WHERE kind = 'facility' AND id = ?", [$m['employer']]); if ($fr) $x['employer'] = (string)((json_decode($fr['data'], true) ?: [])['name'] ?? ''); } }
    if ($sh['email'] && trim((string)($r['email'] ?? '')) !== '') $x['email'] = $r['email'];
    $o[$r['id']] = $x;   // niemals Noten, Fehlzeiten o. Ä.
  }
  return $o;
}
const CASH_KINDS = ['zahlung', 'einnahme', 'ausgabe'];
function cash_cfg(): array { $c = get_setting('cash_cfg', []); if (!is_array($c)) $c = [];
  $ym = function ($v) { return is_string($v) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v) ? $v : ''; };
  return ['soll' => max(0, (int)($c['soll'] ?? 0)), 'purpose' => (string)($c['purpose'] ?? ''), 'over' => is_array($c['over'] ?? null) ? $c['over'] : [],
    'mode' => ($c['mode'] ?? '') === 'monthly' ? 'monthly' : 'fix', 'rate' => max(0, (int)($c['rate'] ?? 0)), 'start' => $ym($c['start'] ?? ''), 'end' => $ym($c['end'] ?? ''),
    'overRate' => is_array($c['overRate'] ?? null) ? $c['overRate'] : []]; }
/* Monatlicher Beitrag: Anzahl fälliger Monate von Start bis heute (einschließlich), höchstens bis Ende */
function cash_months(array $c): int {
  if ($c['mode'] !== 'monthly' || $c['start'] === '') return 0;
  $n = function ($ym) { [$y, $m] = array_map('intval', explode('-', $ym)); return $y * 12 + $m - 1; };
  $now = (int)date('Y') * 12 + (int)date('n') - 1; $to = $c['end'] !== '' ? min($now, $n($c['end'])) : $now;
  return max(0, $to - $n($c['start']) + 1);
}
function cents_in($v): int {
  $t = str_replace([' ', '€', "\xc2\xa0"], '', trim((string)$v)); if ($t === '') return 0;
  if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $t)) $t = str_replace('.', '', $t);
  $t = str_replace(',', '.', $t); if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $t)) fail('Bitte einen gültigen Betrag angeben (z. B. 12,50).');
  return (int)round((float)$t * 100);
}
function cash_students(): array { return qa("SELECT id, name FROM users WHERE role = 'schueler' AND active = 1 ORDER BY name"); }
function cash_snapshot(array $me): array {
  $cfg = cash_cfg(); $man = can($me, 'cash_manage');
  $paid = []; foreach (qa("SELECT student_id, SUM(amount) s FROM cash_tx WHERE kind = 'zahlung' GROUP BY student_id") as $r) $paid[$r['student_id']] = (int)$r['s'];
  $sum = function ($k) { return (int)(q1('SELECT COALESCE(SUM(amount), 0) s FROM cash_tx WHERE kind = ?', [$k])['s'] ?? 0); };
  $months = cash_months($cfg); $mon = $cfg['mode'] === 'monthly';
  $rateOf = function ($sid) use ($cfg) { return array_key_exists($sid, $cfg['overRate']) ? max(0, (int)$cfg['overRate'][$sid]) : $cfg['rate']; };
  $studs = cash_students(); $sollOf = function ($sid) use ($cfg, $mon, $months, $rateOf) { return $mon ? $rateOf($sid) * $months : (array_key_exists($sid, $cfg['over']) ? max(0, (int)$cfg['over'][$sid]) : $cfg['soll']); };
  $per = []; $sollTotal = 0; $open = 0; $openSum = 0;
  foreach ($studs as $st) { $so = $sollOf($st['id']); $pd = $paid[$st['id']] ?? 0; $sollTotal += $so; if ($pd < $so) { $open++; $openSum += $so - $pd; }
    $per[] = ['id' => $st['id'], 'soll' => $so, 'paid' => $pd, 'own' => $mon ? array_key_exists($st['id'], $cfg['overRate']) : array_key_exists($st['id'], $cfg['over']), 'rate' => $mon ? $rateOf($st['id']) : null]; }
  $z = $sum('zahlung'); $e = $sum('einnahme'); $a = $sum('ausgabe');
  $tx = qa($man ? 'SELECT * FROM cash_tx ORDER BY date DESC, created DESC' : "SELECT * FROM cash_tx WHERE kind <> 'zahlung' OR student_id = ? ORDER BY date DESC, created DESC", $man ? [] : [$me['id']]);
  $o = ['soll' => $mon ? $cfg['rate'] * $months : $cfg['soll'], 'purpose' => $cfg['purpose'], 'manage' => $man,
    'mode' => $cfg['mode'], 'rate' => $cfg['rate'], 'start' => $cfg['start'], 'end' => $cfg['end'], 'months' => $months, 'fixSoll' => $cfg['soll'],
    'sum' => ['paid' => $z, 'income' => $e, 'expense' => $a, 'balance' => $z + $e - $a, 'sollTotal' => $sollTotal, 'open' => $open, 'openSum' => $openSum, 'students' => count($studs)],
    'tx' => array_map(function ($r) { return ['id' => $r['id'], 'kind' => $r['kind'], 'studentId' => $r['student_id'], 'amount' => (int)$r['amount'], 'date' => $r['date'], 'title' => $r['title'], 'note' => $r['note'], 'by' => $r['by_id']]; }, $tx)];
  if ($man) $o['students'] = $per;
  else foreach ($per as $p) if ($p['id'] === $me['id']) $o['mine'] = $p;
  return $o;
}
/* Vorschau: nur sichere, vom Browser darstellbare Typen werden "inline" ausgeliefert */
function preview_type(string $name, string $mime): string {
  $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $map = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp', 'avif' => 'image/avif', 'svg' => 'image/svg+xml',
    'pdf' => 'application/pdf', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'aac' => 'audio/aac', 'flac' => 'audio/flac',
    'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'mov' => 'video/quicktime'];
  if (isset($map[$ext])) return $map[$ext];
  if (in_array($ext, ['txt', 'md', 'csv', 'tsv', 'log', 'json', 'xml', 'html', 'htm', 'css', 'js', 'ts', 'py', 'php', 'java', 'c', 'cpp', 'h', 'sql', 'yml', 'yaml', 'ini', 'cfg', 'tex', 'rtf'], true) || str_starts_with($mime, 'text/')) return 'text/plain; charset=utf-8';
  return '';
}
function serve_inline(string $path, string $type, string $name): void {
  $size = filesize($path); $start = 0; $end = $size - 1;
  header('Content-Type: ' . $type); header('X-Content-Type-Options: nosniff'); header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=600');
  header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($name));
  header('X-Frame-Options: SAMEORIGIN');
  header($type !== 'application/pdf' ? "Content-Security-Policy: default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'; sandbox" : "Content-Security-Policy: frame-ancestors 'self'");
  if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m) && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); } else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); return; }
    http_response_code(206); header("Content-Range: bytes $start-$end/$size");
  }
  header('Content-Length: ' . ($end - $start + 1)); @set_time_limit(0); while (ob_get_level()) ob_end_clean();
  $fh = fopen($path, 'rb'); fseek($fh, $start); $left = $end - $start + 1;
  while ($left > 0 && !feof($fh)) { $chunk = fread($fh, (int)min(65536, $left)); if ($chunk === false) break; echo $chunk; $left -= strlen($chunk); flush(); }
  fclose($fh);
}
const COLLAB_KINDS = ['richtkarte', 'hkitem'];
const HK_TYPES = ['sieb', 'material', 'geraet'];
const AUTHOR_KINDS = ['opstd', 'instrument'];
const INST_CATS = ['schneiden', 'fassen', 'klemmen', 'nadelhalter', 'haken', 'spreizer', 'knochen', 'sauger', 'lap', 'sonstiges'];
const INST_SEED = <<<'INSTSEED'
[{"name": "Skalpellgriff Nr. 3", "aka": "Bard-Parker-Griff", "cat": "schneiden", "pic": "skalpell", "areas": ["Grundsieb"], "descr": "Flacher Metallgriff mit Klingenaufnahme für kleine Klingen (Nr. 10–15). Längere Variante Nr. 3L für tiefe Wunden. Griff Nr. 4 nimmt die großen Klingen (Nr. 20–25) auf.", "use": "Hautschnitt und scharfe Präparation.", "tips": "Klinge immer mit Nadelhalter auf- und abziehen – nie mit den Fingern. Skalpell in der Nierenschale oder neutralen Zone anreichen, nicht direkt in die Hand."}, {"name": "Skalpellklingen Nr. 10, 11, 15, 20, 23", "aka": "", "cat": "schneiden", "pic": "klinge", "areas": ["Grundsieb"], "descr": "Nr. 10: große, bauchige Klinge. Nr. 11: spitze, dreieckige Stichklinge. Nr. 15: kleine, bauchige Klinge für feine Schnitte. Nr. 20/23: große Klingen für Griff Nr. 4.", "use": "Nr. 10/20/23 für Hautschnitte, Nr. 11 für Stichinzisionen (z. B. Trokar, Drainage, Arteriotomie), Nr. 15 für feine Schnitte.", "tips": "Benutzte Klingen sofort in den Abwurfbehälter. Klingen werden gezählt (Zählkontrolle)."}, {"name": "Präparierschere nach Metzenbaum", "aka": "Metz", "cat": "schneiden", "pic": "schere_gebogen", "areas": ["Grundsieb"], "descr": "Lange, schlanke Schere mit kurzen, meist gebogenen Blättern und stumpfen Spitzen. Gibt es in vielen Längen.", "use": "Feine, stumpfe und scharfe Präparation von zartem Gewebe, z. B. Peritoneum oder Gefäßscheiden.", "tips": "Nicht für Fäden oder derbes Gewebe nehmen – sonst wird sie stumpf. Gebogene Scheren mit der Krümmung nach oben anreichen."}, {"name": "Präparierschere nach Mayo", "aka": "", "cat": "schneiden", "pic": "schere_gebogen", "areas": ["Grundsieb"], "descr": "Kräftige Schere mit längeren, breiten Blättern, gerade oder gebogen, stumpf-stumpf.", "use": "Schneiden von derbem Gewebe wie Faszien, Muskeln und Sehnen.", "tips": "Die gerade Mayo-Schere wird oft als Fadenschere benutzt."}, {"name": "Fadenschere", "aka": "Ligaturschere", "cat": "schneiden", "pic": "schere_gerade", "areas": ["Grundsieb"], "descr": "Gerade, kräftige Schere mit stumpfen Spitzen (häufig eine gerade Mayo- oder Cooper-Schere).", "use": "Abschneiden von Fäden und Ligaturen.", "tips": "Eigene Schere für Fäden bereithalten, damit die Präparierscheren scharf bleiben."}, {"name": "Verbandschere nach Lister", "aka": "", "cat": "schneiden", "pic": "schere_lister", "areas": ["Grundsieb"], "descr": "Abgewinkelte Schere; das untere Blatt ist länger und hat einen Knopf an der Spitze.", "use": "Aufschneiden von Verbänden und Kompressen, ohne die Haut zu verletzen.", "tips": "Mit dem Knopf-Blatt zur Haut hin schneiden."}, {"name": "Gefäßschere nach Potts-Smith", "aka": "Potts-Schere", "cat": "schneiden", "pic": "schere_winkel", "areas": ["Gefäßchirurgie"], "descr": "Feine Schere mit abgewinkelten Blättern (z. B. 25°, 45°, 60°) und spitzen Enden.", "use": "Erweitern einer Arteriotomie, Anschrägen von Gefäßen und Prothesen.", "tips": "Sehr empfindlich – nicht für Fäden benutzen, Spitzen beim Aufbereiten schützen."}, {"name": "Feine Präparierschere (Iris-/Stevens-Schere)", "aka": "", "cat": "schneiden", "pic": "schere_fein", "areas": ["Plastische Chirurgie", "Handchirurgie"], "descr": "Kleine Schere mit kurzen, feinen, spitzen oder stumpfen Blättern, gerade oder gebogen.", "use": "Feine Präparation, z. B. in der Hand-, Augen- und plastischen Chirurgie.", "tips": ""}, {"name": "Chirurgische Pinzette", "aka": "", "cat": "fassen", "pic": "pinzette_chir", "areas": ["Grundsieb"], "descr": "Pinzette mit Zähnen an der Spitze (meist 1:2-Zähnung).", "use": "Sicheres Fassen von derbem Gewebe wie Haut, Faszie und Muskulatur, z. B. bei der Hautnaht.", "tips": "Nicht für Gefäße, Darm oder Organe – die Zähne verletzen das Gewebe."}, {"name": "Anatomische Pinzette", "aka": "", "cat": "fassen", "pic": "pinzette_anat", "areas": ["Grundsieb"], "descr": "Pinzette ohne Zähne, mit quer geriffelten Spitzen.", "use": "Fassen von empfindlicherem Gewebe, Tupfern und Nahtmaterial.", "tips": ""}, {"name": "Atraumatische Pinzette nach DeBakey", "aka": "DeBakey", "cat": "fassen", "pic": "pinzette_debakey", "areas": ["Grundsieb", "Gefäßchirurgie"], "descr": "Schlanke Pinzette mit feinen Längsrillen in der Mitte (DeBakey-Profil), greift ohne Quetschen.", "use": "Fassen von Gefäßen, Darm und anderen empfindlichen Strukturen.", "tips": "Standardpinzette in der Gefäß- und Viszeralchirurgie."}, {"name": "Adson-Pinzette", "aka": "", "cat": "fassen", "pic": "pinzette_adson", "areas": ["Grundsieb"], "descr": "Kurze Pinzette mit breitem Griffteil und feiner, schmaler Spitze, chirurgisch (mit Zähnen) oder anatomisch.", "use": "Feines Fassen der Haut, z. B. bei der Intrakutannaht.", "tips": ""}, {"name": "Bajonettpinzette", "aka": "", "cat": "fassen", "pic": "pinzette_bajonett", "areas": ["Neurochirurgie", "HNO"], "descr": "Pinzette mit bajonettförmig abgewinkeltem Schaft, damit die Hand nicht die Sicht verdeckt.", "use": "Arbeiten in tiefen, engen Zugängen (Nase, Ohr, Schädel).", "tips": "Gibt es auch als bipolare Koagulationspinzette."}, {"name": "Bipolare Pinzette", "aka": "", "cat": "fassen", "pic": "pinzette_bipolar", "areas": ["Grundsieb"], "descr": "Isolierte Pinzette mit Kabelanschluss; der Strom fließt nur zwischen den beiden Spitzen.", "use": "Gezielte Blutstillung (Koagulation) an kleinen Gefäßen, besonders in der Nähe empfindlicher Strukturen.", "tips": "Spitzen sauber halten (feuchte Kompresse), damit nichts anklebt. Kabel sicher fixieren."}, {"name": "Péan-Klemme", "aka": "Péan", "cat": "klemmen", "pic": "klemme_gerade", "areas": ["Grundsieb"], "descr": "Klemme mit Ringgriffen und Sperre (Raste); Maulteile durchgehend quer gerieft, ohne Zahn. Gerade oder gebogen.", "use": "Blutstillung (Abklemmen von Gefäßen), Fassen von Gewebe und Fäden.", "tips": "Gebogene Klemmen mit der Krümmung nach oben anreichen."}, {"name": "Kocher-Klemme", "aka": "Kocher", "cat": "klemmen", "pic": "klemme_kocher", "areas": ["Grundsieb"], "descr": "Kräftige Klemme mit quer geriffelten Maulteilen und 1:2-Zahn an der Spitze. Gerade oder gebogen.", "use": "Fassen von derbem Gewebe wie Faszie, Sehnen und Bauchdecke.", "tips": "Nicht an Gefäßen oder Darm verwenden – der Zahn verletzt das Gewebe."}, {"name": "Mosquito-Klemme", "aka": "", "cat": "klemmen", "pic": "klemme_fein", "areas": ["Grundsieb"], "descr": "Kleine, feine Klemme (meist nach Halsted), gerade oder gebogen.", "use": "Blutstillung an kleinen Gefäßen, Fassen von Fäden („Fadenklemme“).", "tips": ""}, {"name": "Overholt-Klemme", "aka": "", "cat": "klemmen", "pic": "klemme_overholt", "areas": ["Grundsieb"], "descr": "Präparier- und Ligaturklemme mit stark gebogenen, schlanken Maulteilen und feinen Spitzen.", "use": "Präparieren, Unterfahren und Abklemmen von Gefäßen; Durchziehen von Ligaturen.", "tips": "Wird oft mit eingespannter Ligatur angereicht („Overholt mit Faden“)."}, {"name": "Mixter-Klemme", "aka": "Rechtwinkelklemme", "cat": "klemmen", "pic": "klemme_winkel", "areas": ["Grundsieb"], "descr": "Rechtwinklig abgebogene Präparierklemme.", "use": "Umfahren von Gefäßen, Gallengang oder anderen Strukturen; Durchziehen von Fäden, Zügeln und Bändchen.", "tips": ""}, {"name": "Allis-Klemme", "aka": "", "cat": "klemmen", "pic": "klemme_allis", "areas": ["Grundsieb"], "descr": "Fasszange mit Ringgriffen und Raste; das Maul hat mehrere feine, ineinandergreifende Zähnchen.", "use": "Fassen und Halten von Gewebe, z. B. Faszie oder Wundränder.", "tips": "Leicht traumatisch – nicht für empfindliche Organe."}, {"name": "Babcock-Klemme", "aka": "", "cat": "klemmen", "pic": "klemme_babcock", "areas": ["Allgemeinchirurgie", "Gynäkologie"], "descr": "Atraumatische Fasszange mit gefensterten, rundlichen Maulteilen ohne Zähne.", "use": "Schonendes Fassen und Halten von Darm, Eileiter, Appendix oder Ureter.", "tips": ""}, {"name": "Duval-Klemme", "aka": "Lungenfasszange", "cat": "klemmen", "pic": "klemme_duval", "areas": ["Allgemeinchirurgie", "Thoraxchirurgie"], "descr": "Atraumatische Fasszange mit großen, dreieckigen, gefensterten Maulteilen.", "use": "Fassen von Lunge und Darm.", "tips": ""}, {"name": "Darmklemme nach Doyen", "aka": "", "cat": "klemmen", "pic": "klemme_darm", "areas": ["Allgemeinchirurgie"], "descr": "Lange, federnde Klemme mit schmalen, längs gerieften Maulteilen, gerade oder gebogen.", "use": "Weiches (atraumatisches) Abklemmen des Darms, z. B. bei Resektion und Anastomose.", "tips": "Darmklemmen werden zum Teil mit Schläuchen überzogen."}, {"name": "Satinsky-Klemme", "aka": "", "cat": "klemmen", "pic": "klemme_satinsky", "areas": ["Gefäßchirurgie"], "descr": "Atraumatische Gefäßklemme mit gebogenem, abgewinkeltem Maul und DeBakey-Profil.", "use": "Teilweises (tangentiales) Ausklemmen großer Gefäße wie Aorta oder V. cava, z. B. für eine Anastomose.", "tips": ""}, {"name": "Gefäßklemme nach DeBakey", "aka": "", "cat": "klemmen", "pic": "klemme_gefaess", "areas": ["Gefäßchirurgie"], "descr": "Atraumatische Gefäßklemme mit DeBakey-Profil, in vielen Formen (gerade, gebogen, abgewinkelt).", "use": "Vorübergehendes Abklemmen von Arterien und Venen.", "tips": "Klemmzeiten mitdenken und dem Team melden, wenn danach gefragt wird."}, {"name": "Bulldog-Klemme", "aka": "", "cat": "klemmen", "pic": "bulldog", "areas": ["Gefäßchirurgie"], "descr": "Kleine, federnde Gefäßklemme ohne Griff.", "use": "Vorübergehendes Abklemmen kleiner Gefäße oder von Bypässen.", "tips": "Klein und leicht zu verlieren – unbedingt mitzählen."}, {"name": "Tuchklemme nach Backhaus", "aka": "", "cat": "sonstiges", "pic": "tuchklemme", "areas": ["Grundsieb"], "descr": "Kleine Klemme mit Ringgriffen und zwei spitzen, gebogenen Enden.", "use": "Befestigen von Abdecktüchern, Kabeln und Schläuchen.", "tips": "Nur in das Tuch klemmen, nicht durch die Haut des Patienten."}, {"name": "Kornzange", "aka": "Tupferzange nach Foerster", "cat": "sonstiges", "pic": "kornzange", "areas": ["Grundsieb"], "descr": "Lange Fasszange mit Ringgriffen, Raste und ringförmigen, gerieften Maulteilen.", "use": "Halten von Tupfern zur Hautdesinfektion; Präparieren mit Stieltupfer.", "tips": ""}, {"name": "Kugelzange", "aka": "", "cat": "sonstiges", "pic": "kugelzange", "areas": ["Gynäkologie"], "descr": "Lange Zange mit einem oder zwei spitzen Haken pro Branche.", "use": "Fassen und Anhaken der Portio (Gebärmutterhals), z. B. bei Kürettage oder Hysterektomie.", "tips": ""}, {"name": "Nadelhalter nach Mayo-Hegar", "aka": "", "cat": "nadelhalter", "pic": "nadelhalter", "areas": ["Grundsieb"], "descr": "Kräftiger Nadelhalter mit Ringgriffen und Raste; kurzes, breites Maul, oft mit Hartmetalleinlage (goldene Griffe).", "use": "Halten der Nadel beim Nähen.", "tips": "Nadel im vorderen Drittel des Maules und etwa im hinteren Drittel der Nadel einspannen. So anreichen, dass die Nadelspitze zur Operateurin zeigt."}, {"name": "Nadelhalter nach Mathieu", "aka": "", "cat": "nadelhalter", "pic": "nadelhalter_mathieu", "areas": ["Grundsieb"], "descr": "Nadelhalter mit gebogenen Federgriffen ohne Ringe und mit Raste, die beim Zudrücken öffnet und schließt.", "use": "Schnelles Nähen mit der ganzen Hand, z. B. bei der Hautnaht.", "tips": ""}, {"name": "Mikronadelhalter nach Castroviejo", "aka": "", "cat": "nadelhalter", "pic": "nadelhalter_mikro", "areas": ["Gefäßchirurgie", "Handchirurgie"], "descr": "Feiner Nadelhalter mit runden Federgriffen und schmalem Maul, mit oder ohne Raste.", "use": "Halten sehr feiner Nadeln (z. B. 6-0 bis 10-0) in der Gefäß- und Mikrochirurgie.", "tips": ""}, {"name": "Langenbeck-Haken", "aka": "", "cat": "haken", "pic": "haken_langenbeck", "areas": ["Grundsieb"], "descr": "Einblättriger Wundhaken mit rechtwinklig abgebogenem Blatt, in vielen Größen.", "use": "Auseinanderhalten der Wundränder bei kleinen und mittelgroßen Zugängen.", "tips": "Paarweise in gleicher Größe anreichen."}, {"name": "Roux-Haken", "aka": "", "cat": "haken", "pic": "haken_roux", "areas": ["Grundsieb"], "descr": "Doppelseitiger Wundhaken mit zwei unterschiedlich großen, abgewinkelten Enden.", "use": "Offenhalten kleiner, oberflächlicher Wunden.", "tips": ""}, {"name": "Volkmann-Haken", "aka": "", "cat": "haken", "pic": "haken_volkmann", "areas": ["Grundsieb"], "descr": "Mehrzinkiger Wundhaken, scharf oder stumpf, mit 2 bis 6 Zinken.", "use": "Auseinanderhalten von Haut und Unterhaut.", "tips": "Scharfe Haken nur an der Haut einsetzen; vorsichtig anreichen – Verletzungsgefahr."}, {"name": "Bauchdeckenhaken nach Fritsch", "aka": "", "cat": "haken", "pic": "haken_fritsch", "areas": ["Allgemeinchirurgie", "Gynäkologie"], "descr": "Breiter, tiefer Wundhaken mit gebogenem Blatt.", "use": "Halten der Bauchdecke bei der Laparotomie.", "tips": ""}, {"name": "Deaver-Haken", "aka": "", "cat": "haken", "pic": "haken_deaver", "areas": ["Allgemeinchirurgie"], "descr": "Breiter, flacher, fragezeichenförmig gebogener Haken.", "use": "Weghalten von Bauchdecke, Leber oder Darm in tiefen Zugängen.", "tips": "Unter den Haken eine feuchte Bauchtuchkompresse legen, um Organe zu schonen."}, {"name": "Darmspatel", "aka": "", "cat": "haken", "pic": "spatel", "areas": ["Allgemeinchirurgie"], "descr": "Flacher, glatter, biegsamer Spatel (z. B. nach Brunner).", "use": "Zurückhalten von Darm und Organen.", "tips": "Kann vom Operateur passend gebogen werden."}, {"name": "Hohmann-Haken", "aka": "", "cat": "haken", "pic": "haken_hohmann", "areas": ["Unfallchirurgie / Orthopädie"], "descr": "Knochenhebel mit schmaler Spitze und breiterem Blatt, gebogen, in vielen Breiten.", "use": "Wird um einen Knochen herum eingesetzt und hebelt Weichteile weg, damit der Knochen gut sichtbar ist.", "tips": "Gibt es mit schmaler und breiter Spitze – auf die gewünschte Größe achten."}, {"name": "Weitlaner-Wundspreizer", "aka": "", "cat": "spreizer", "pic": "spreizer_weitlaner", "areas": ["Grundsieb"], "descr": "Selbsthaltender Wundspreizer mit Ringgriffen, Raste und gebogenen, mehrzinkigen Branchen (scharf oder stumpf).", "use": "Offenhalten kleinerer Wunden, ohne dass jemand halten muss.", "tips": ""}, {"name": "Gelpi-Spreizer", "aka": "", "cat": "spreizer", "pic": "spreizer_gelpi", "areas": ["Unfallchirurgie / Orthopädie", "Neurochirurgie"], "descr": "Selbsthaltender Spreizer mit je einer spitzen, nach außen gebogenen Zinke.", "use": "Offenhalten tiefer, schmaler Wunden, z. B. an der Wirbelsäule.", "tips": ""}, {"name": "Bauchdeckenrahmen", "aka": "", "cat": "spreizer", "pic": "rahmen", "areas": ["Allgemeinchirurgie"], "descr": "Selbsthaltender Rahmen- oder Bügelspreizer (z. B. nach Kirschner) mit einsetzbaren Blättern.", "use": "Offenhalten der Bauchhöhle bei großer Laparotomie.", "tips": "Teile beim Zusammensetzen und Zerlegen vollständig zählen."}, {"name": "Rippenspreizer nach Finochietto", "aka": "", "cat": "spreizer", "pic": "spreizer_rippe", "areas": ["Thoraxchirurgie"], "descr": "Großer Spreizer mit Zahnstange und Kurbel, zwei breite Blätter.", "use": "Spreizen der Rippen bei der Thorakotomie.", "tips": ""}, {"name": "Raspatorium", "aka": "", "cat": "knochen", "pic": "raspatorium", "areas": ["Unfallchirurgie / Orthopädie"], "descr": "Instrument mit breiter, scharfkantiger Platte (z. B. nach Langenbeck oder Williger).", "use": "Abschieben der Knochenhaut (Periost) vom Knochen.", "tips": ""}, {"name": "Elevatorium nach Freer", "aka": "", "cat": "knochen", "pic": "elevatorium", "areas": ["Neurochirurgie", "HNO"], "descr": "Schlankes, doppelseitiges Instrument mit stumpfen, abgerundeten Enden.", "use": "Vorsichtiges Ablösen und Abheben von Weichteilen, Schleimhaut, Periost oder Dura.", "tips": ""}, {"name": "Hohlmeißelzange nach Luer", "aka": "Luer", "cat": "knochen", "pic": "luer", "areas": ["Unfallchirurgie / Orthopädie"], "descr": "Zange mit Federgriffen und löffelförmigen, scharfen Maulteilen.", "use": "Abtragen (Abknabbern) von Knochen in kleinen Stücken.", "tips": "Knochenstückchen nach jedem Biss vom Maul entfernen (feuchte Kompresse)."}, {"name": "Knochenschneidezange nach Liston", "aka": "", "cat": "knochen", "pic": "liston", "areas": ["Unfallchirurgie / Orthopädie", "Thoraxchirurgie"], "descr": "Kräftige Zange mit scharfen, schneidenden Maulteilen, gerade oder gebogen.", "use": "Durchtrennen von Knochen, z. B. Rippen oder kleine Röhrenknochen.", "tips": ""}, {"name": "Repositionszange (spitz)", "aka": "", "cat": "knochen", "pic": "repozange", "areas": ["Unfallchirurgie / Orthopädie"], "descr": "Zange mit Raste und zwei spitzen, gebogenen Enden (z. B. Weber-Zange).", "use": "Einrichten (Reponieren) von Knochenbrüchen und Halten während der Osteosynthese.", "tips": ""}, {"name": "Meißel und Osteotom", "aka": "", "cat": "knochen", "pic": "meissel", "areas": ["Unfallchirurgie / Orthopädie"], "descr": "Meißel: einseitig angeschliffene Schneide. Osteotom: beidseitig angeschliffen. In verschiedenen Breiten.", "use": "Durchtrennen oder Abtragen von Knochen zusammen mit dem Hammer.", "tips": "Schneiden vor Beschädigung schützen."}, {"name": "Chirurgischer Hammer", "aka": "", "cat": "knochen", "pic": "hammer", "areas": ["Unfallchirurgie / Orthopädie"], "descr": "Hammer aus Metall, oft mit Kunststoff- oder Nylonkappe.", "use": "Schlagen auf Meißel, Osteotom, Raspel oder Einschläger.", "tips": ""}, {"name": "Scharfer Löffel nach Volkmann", "aka": "", "cat": "knochen", "pic": "loeffel", "areas": ["Grundsieb"], "descr": "Doppelseitiges Instrument mit scharfkantigen Löffeln in verschiedenen Größen.", "use": "Auskratzen (Kürettage) von Gewebe, Granulationen oder Knochenhöhlen.", "tips": "Gewebe wird oft in die Histologie gegeben – Material sichern."}, {"name": "Yankauer-Sauger", "aka": "", "cat": "sauger", "pic": "sauger_yankauer", "areas": ["Grundsieb"], "descr": "Starres, gebogenes Saugrohr mit abgerundeter, mehrfach gelochter Spitze.", "use": "Absaugen von Blut und Spülflüssigkeit im OP-Gebiet, auch im Mund und Rachen.", "tips": ""}, {"name": "Poole-Sauger", "aka": "", "cat": "sauger", "pic": "sauger_poole", "areas": ["Allgemeinchirurgie"], "descr": "Gerades Saugrohr mit abnehmbarer, siebartig gelochter Hülse.", "use": "Absaugen großer Flüssigkeitsmengen in der Bauchhöhle, ohne dass Gewebe angesaugt wird.", "tips": ""}, {"name": "Frazier-Sauger", "aka": "", "cat": "sauger", "pic": "sauger_frazier", "areas": ["Neurochirurgie", "HNO"], "descr": "Dünnes, abgewinkeltes Saugrohr mit Fingerloch zum Regulieren des Sogs.", "use": "Feines, gezieltes Absaugen in engen Zugängen.", "tips": "Mit Mandrin (Draht) wird das Rohr freigemacht, wenn es verstopft."}, {"name": "Veress-Nadel", "aka": "", "cat": "lap", "pic": "veress", "areas": ["Laparoskopie"], "descr": "Kanüle mit stumpfem, federndem Innenstab, der die Spitze nach dem Durchstechen schützt.", "use": "Anlegen des Pneumoperitoneums (Bauchhöhle mit CO₂ füllen) vor dem ersten Trokar.", "tips": "Vor Gebrauch die Feder und den Durchfluss prüfen."}, {"name": "Trokar", "aka": "", "cat": "lap", "pic": "trokar", "areas": ["Laparoskopie"], "descr": "Hülse mit Ventil und Gasanschluss plus Obturator (Dorn), meist 5, 10 oder 12 mm.", "use": "Zugang in die Bauchhöhle für Optik und Instrumente.", "tips": "Durchmesser der Instrumente zum Trokar passend vorbereiten."}, {"name": "Laparoskopische Fasszange", "aka": "Grasper", "cat": "lap", "pic": "lap_fasszange", "areas": ["Laparoskopie"], "descr": "Lange, dünne Zange (meist 5 mm) mit drehbarem Schaft, atraumatisch oder traumatisch.", "use": "Fassen und Halten von Gewebe bei der Laparoskopie.", "tips": "Teile prüfen und vollständig zusammensetzen."}, {"name": "Laparoskopische Schere", "aka": "", "cat": "lap", "pic": "lap_schere", "areas": ["Laparoskopie"], "descr": "Lange 5-mm-Schere (z. B. Metzenbaum-Form), meist mit HF-Anschluss.", "use": "Schneiden und Präparieren bei der Laparoskopie, auch mit Koagulation.", "tips": "Isolierung auf Schäden prüfen."}, {"name": "Clipapplikator", "aka": "", "cat": "lap", "pic": "clip", "areas": ["Laparoskopie", "Allgemeinchirurgie"], "descr": "Zange, die Titan- oder Kunststoffclips auf Gefäße setzt (offen oder laparoskopisch).", "use": "Verschließen von Gefäßen und Gängen, z. B. Ductus cysticus und A. cystica bei der Cholezystektomie.", "tips": "Clipgröße zum Applikator passend wählen."}, {"name": "Laparoskop (Optik)", "aka": "", "cat": "lap", "pic": "optik", "areas": ["Laparoskopie"], "descr": "Starre Optik (meist 10 mm, 0° oder 30°) mit Anschluss für Lichtkabel und Kamera.", "use": "Sicht in die Bauchhöhle.", "tips": "Sehr empfindlich: nie werfen oder knicken. Vor Gebrauch anwärmen, damit sie nicht beschlägt."}, {"name": "Hautklammergerät", "aka": "Skin-Stapler", "cat": "sonstiges", "pic": "klammergeraet", "areas": ["Grundsieb"], "descr": "Einweggerät, das Metallklammern in die Haut setzt.", "use": "Schneller Hautverschluss.", "tips": "Zum Entfernen gibt es einen eigenen Klammerentferner."}, {"name": "Lineares Klammernahtgerät", "aka": "GIA-Stapler", "cat": "sonstiges", "pic": "stapler", "areas": ["Allgemeinchirurgie"], "descr": "Gerät mit auswechselbaren Magazinen, das Gewebe klammert und gleichzeitig durchtrennt.", "use": "Darmresektion und Anastomosen.", "tips": "Magazingröße und Klammerhöhe genau nach Ansage anreichen."}, {"name": "Knopfsonde und Hohlsonde", "aka": "", "cat": "sonstiges", "pic": "sonde", "areas": ["Grundsieb"], "descr": "Knopfsonde: biegsamer Stab mit abgerundetem Ende. Hohlsonde: Rinnenförmige Sonde.", "use": "Sondieren von Fisteln und Wundkanälen; die Hohlsonde dient als Leitschiene für Skalpell oder Schere.", "tips": ""}]
INSTSEED;
if (!defined('COMMONS_BASE')) define('COMMONS_BASE', 'https://commons.wikimedia.org');
/* Dateiname aus einem Wikimedia-Commons-/Wikipedia-Link ermitteln */
function commons_name(string $u): string {
  $u = trim($u); if ($u === '') return '';
  if (preg_match('/(?:File|Datei|Image|Bild):([^#?&\/]+\.(?:jpe?g|png|gif|webp|tiff?))/iu', rawurldecode($u), $m)) return str_replace(' ', '_', $m[1]);
  $p = parse_url($u); if (!$p || empty($p['host']) || !preg_match('/(^|\.)wikimedia\.org$/i', $p['host'])) return '';
  $seg = array_values(array_filter(explode('/', rawurldecode($p['path'] ?? '')), 'strlen')); if (!$seg) return '';
  $last = end($seg); if (preg_match('/^\d+px-/', $last) && count($seg) > 1) $last = $seg[count($seg) - 2];
  return preg_match('/\.(jpe?g|png|gif|webp|tiff?)$/i', $last) ? str_replace(' ', '_', $last) : '';
}
function commons_host_ok(string $url): bool {
  $p = parse_url($url); $b = parse_url(COMMONS_BASE); if (!$p || empty($p['host'])) return false;
  if (($p['scheme'] ?? '') === 'https' && preg_match('/(^|\.)wikimedia\.org$/i', $p['host'])) return true;
  return ($p['host'] ?? '') === ($b['host'] ?? '-') && ($p['port'] ?? 0) === ($b['port'] ?? 0) && ($p['scheme'] ?? '') === ($b['scheme'] ?? '');
}
function commons_fetch(string $name): array {
  $ua = ['User-Agent: Lumen-OTA-Portal/' . APP_VERSION . ' (Ausbildungsportal; Bildimport Instrumentenkunde)', 'Accept: application/json'];
  try { [$code, $res] = http_req('GET', COMMONS_BASE . '/w/api.php?' . http_build_query(['action' => 'query', 'titles' => 'File:' . $name, 'prop' => 'imageinfo', 'iiprop' => 'url|mime|extmetadata', 'iiurlwidth' => 1280, 'iiextmetadatafilter' => 'Artist|LicenseShortName|Credit', 'format' => 'json', 'formatversion' => 2]), $ua, null, 20); }
  catch (RuntimeException $e) { fail('Wikimedia Commons ist vom Server aus nicht erreichbar.', 502); }
  $j = json_decode($res, true); $ii = $j['query']['pages'][0]['imageinfo'][0] ?? null;
  if ($code >= 400 || !is_array($ii)) fail('Dieses Bild wurde auf Wikimedia Commons nicht gefunden. Bitte den Link zur Datei-Seite (…/wiki/File:…) einfügen.');
  $img = (string)($ii['thumburl'] ?? $ii['url'] ?? ''); if (!commons_host_ok($img)) fail('Ungültige Bildadresse.');
  try { [$c2, $bin] = http_req('GET', $img, ['User-Agent: Lumen-OTA-Portal/' . APP_VERSION], null, 30); } catch (RuntimeException $e) { fail('Das Bild konnte nicht geladen werden.', 502); }
  if ($c2 >= 400 || $bin === '' || strlen($bin) > 15 * 1048576) fail('Das Bild konnte nicht geladen werden.');
  $md = $ii['extmetadata'] ?? []; $clean = function ($v) { return cut(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 120); };
  $artist = $clean($md['Artist']['value'] ?? '') ?: 'unbekannt'; $lic = $clean($md['LicenseShortName']['value'] ?? '') ?: 'siehe Quelle';
  return ['bin' => $bin, 'credit' => 'Foto: ' . $artist . ' · ' . $lic . ' · Wikimedia Commons', 'link' => (string)($ii['descriptionurl'] ?? (COMMONS_BASE . '/wiki/File:' . rawurlencode($name)))];
}
function inst_seed(): void {
  if ((int)get_setting('inst_seed', 0) >= 1) return;
  $list = json_decode(INST_SEED, true) ?: []; $t = now_iso(); $by = (q1("SELECT id FROM users WHERE role = 'admin' ORDER BY created LIMIT 1") ?: [])['id'] ?? null;
  db()->beginTransaction();
  foreach ($list as $i) { $i['author'] = ''; q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'instrument', NULL, ?, ?, ?, ?)", [nid(), json_encode($i, JSON_UNESCAPED_UNICODE), $t, $t, $by]); }
  db()->commit(); set_setting('inst_seed', 1);
}
const OPSTD_TYPES = ['tisch', 'tipp', 'info', 'instrumente', 'lagerung'];
/* HEIC/HEIF (iPhone) → JPEG auf dem Server: Imagick mit HEIC-Unterstützung oder ein Kommandozeilen-Werkzeug (falls der Hoster eins anbietet) */
function is_heic_bin(string $head): bool { return strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1', 'avci'], true); }
function heic_to_jpeg(string $src, int $max = 3000): ?string {
  if (class_exists('Imagick')) {
    try { $fmts = Imagick::queryFormats('HEI*');
      if ($fmts) { $im = new Imagick($src); $im->setIteratorIndex(0); if (method_exists($im, 'autoOrient')) $im->autoOrient(); elseif (method_exists($im, 'autoOrientImage')) $im->autoOrientImage();
        if (max($im->getImageWidth(), $im->getImageHeight()) > $max) $im->thumbnailImage($max, $max, true);
        $im->setImageFormat('jpeg'); $im->setImageCompressionQuality(88); $im->stripImage(); $b = $im->getImageBlob(); $im->clear(); if ($b !== '') return $b; } } catch (Throwable $e) {}
  }
  $dis = array_map('trim', explode(',', (string)ini_get('disable_functions')));
  if (!function_exists('exec') || in_array('exec', $dis, true)) return null;
  $out = tempnam(sys_get_temp_dir(), 'hc') . '.jpg'; $s = escapeshellarg($src); $o = escapeshellarg($out); $m = (int)$max;
  foreach (["magick $s -auto-orient -resize {$m}x{$m}\> -quality 88 $o", "convert $s -auto-orient -resize {$m}x{$m}\> -quality 88 $o", "heif-convert -q 88 $s $o"] as $cmd) {
    @exec($cmd . ' 2>/dev/null', $x, $rc);
    if ($rc === 0 && is_file($out) && filesize($out) > 0) { $b = file_get_contents($out); @unlink($out); $i = @getimagesizefromstring($b); if ($i && $i[2] === IMAGETYPE_JPEG) return $b; }
  }
  @unlink($out); return null;
}
const RFILE_INLINE_IMG = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
function books_admin(array $u): bool { return is_super($u) || can($u, 'books_manage'); }
function sig_on(): bool { return (string)get_setting('signatures_enabled', pm() ? '0' : '1') === '1'; }
function is_super(array $u): bool { return $u['role'] === 'admin' || $u['role'] === 'developer'; }
function is_dev(array $u): bool { return $u['role'] === 'developer'; }
function sub_files_for(string $where, array $p): array { return qcol('SELECT s.file_stored FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE s.file_stored IS NOT NULL AND ' . $where, $p); }
function store_upload(array $f, int $i = -1): array {
  $name = $i < 0 ? $f['name'] : $f['name'][$i]; $tmp = $i < 0 ? $f['tmp_name'] : $f['tmp_name'][$i]; $err = (int)($i < 0 ? $f['error'] : $f['error'][$i]); $size = (int)($i < 0 ? $f['size'] : $f['size'][$i]);
  $clean = cut(trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', basename((string)$name)) ?? ''), 200) ?: 'datei';
  if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) fail("„{$clean}“ ist zu groß (Serverlimit).");
  if ($err !== UPLOAD_ERR_OK) fail("„{$clean}“ konnte nicht hochgeladen werden.");
  if ($size > MAX_UPLOAD_MB * 1048576) fail("„{$clean}“ ist größer als " . MAX_UPLOAD_MB . ' MB.');
  $stored = bin2hex(random_bytes(16));
  if (!move_uploaded_file($tmp, DATA_DIR . '/files/' . $stored)) fail("„{$clean}“ konnte nicht gespeichert werden.", 500);
  return [$clean, $size, $stored];
}
function send_file(string $path, string $name): void {
  if (!is_file($path)) fail('Die Datei fehlt auf dem Server.', 404);
  $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
  header('Content-Type: application/octet-stream');
  header('Content-Length: ' . filesize($path));
  header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name));
  @set_time_limit(0);
  while (ob_get_level()) ob_end_clean();
  readfile($path);
  exit;
}
function week_ok(string $w): bool { return (bool)preg_match('/^\d{4}-W(0[1-9]|[1-4]\d|5[0-3])$/', $w); }
function wk(array $in, string $k = 'week'): string { $w = s($in, $k, 8); if (!week_ok($w)) fail('Ungültige Kalenderwoche.'); return $w; }
function sub_team_ids(string $id): array { return qcol('SELECT id FROM teams WHERE parent_id = ?', [$id]); }
function brand_raw(): array {
  $b = get_setting('brand', []); if (!is_array($b)) $b = [];
  if (array_key_exists('logo', $b) && (!is_string($b['logo']) || !is_file(DATA_DIR . '/files/' . basename($b['logo'])))) {
    /* Reparatur: frühere Version hat beim Speichern den Dateinamen überschrieben – neueste Logo-Datei wieder zuordnen */
    $files = glob(DATA_DIR . '/files/logo_*') ?: []; usort($files, function ($x, $y) { return filemtime($y) <=> filemtime($x); });
    if ($files) { $b['logo'] = basename($files[0]); $b['logoV'] = filemtime($files[0]); } else unset($b['logo']);
    set_setting('brand', $b);
  }
  return $b;
}
function brand(): array {
  $b = brand_raw();
  return ['name' => $b['name'] ?? 'Bildungszentrum', 'sub' => $b['sub'] ?? '', 'address' => $b['address'] ?? '', 'footer' => $b['footer'] ?? '', 'color' => $b['color'] ?? '#0e7480',
    'style' => $b['style'] ?? 'modern', 'logoPos' => $b['logoPos'] ?? 'left', 'logoH' => (int)($b['logoH'] ?? 16), 'logo' => !empty($b['logo']), 'logoV' => (int)($b['logoV'] ?? 0), 'appLogo' => !empty($b['appLogo']), 'appLogoV' => (int)($b['appLogoV'] ?? 0), 'appName' => (string)($b['appName'] ?? '')];
}
/* ---------- Microsoft 365 (Entra ID, Outlook, Teams) ----------
   Delegierte Berechtigungen über Microsoft Graph. Tokens werden verschlüsselt (AES-256-GCM) gespeichert. */
if (!defined('MS_LOGIN_BASE')) define('MS_LOGIN_BASE', 'https://login.microsoftonline.com');
if (!defined('MS_GRAPH_BASE')) define('MS_GRAPH_BASE', 'https://graph.microsoft.com/v1.0');
const MS_FEATURES = ['login', 'calendar', 'teams', 'mail', 'channels', 'files'];
function ms_cfg(): array { $c = get_setting('ms', []); return is_array($c) ? $c : []; }
function ms_ready(): bool { $c = ms_cfg(); return !empty($c['enabled']) && !empty($c['tenant']) && !empty($c['clientId']) && !empty($c['secret']); }
function ms_feature(string $f): bool { if (!ms_ready()) return false; $c = ms_cfg(); return !empty($c['features'][$f]); }
function ms_key(): string {
  $f = DATA_DIR . '/.mskey';
  if (!is_file($f)) { @file_put_contents($f, random_bytes(32)); @chmod($f, 0600); }
  $k = (string)@file_get_contents($f); if (strlen($k) !== 32) fail('Schlüsseldatei für Microsoft 365 fehlt oder ist beschädigt.', 500); return $k;
}
function ms_enc(string $p): string { $iv = random_bytes(12); $tag = ''; $c = openssl_encrypt($p, 'aes-256-gcm', ms_key(), OPENSSL_RAW_DATA, $iv, $tag); return base64_encode($iv . $tag . $c); }
function ms_dec(string $e): string { $r = base64_decode($e, true); if ($r === false || strlen($r) < 29) return ''; $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', ms_key(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16)); return $p === false ? '' : $p; }
/* ===================== easySoft-Anbindung (eigenes Konto) =====================
   Liest Noten, Fehlzeiten, Einsätze und Stundenplan aus dem easySoft-Publish-Portal der Schule
   – ausschließlich die Daten, die das hinterlegte easySoft-Konto selbst sehen darf. */
if (!defined('ES_TZ')) define('ES_TZ', 'Europe/Berlin');
if (!function_exists('str_contains')) { function str_contains(string $h, string $n): bool { return $n === '' || strpos($h, $n) !== false; } }
if (!function_exists('str_starts_with')) { function str_starts_with(string $h, string $n): bool { return strncmp($h, $n, strlen($n)) === 0; } }
const ES_DEFAULT_BASE = 'https://easysoft-wie.asklepios.com';
const ES_MODULES = ['TPL' => 'Stundenplan', 'LNW' => 'Leistungsnachweise', 'FLZ' => 'Fehlzeiten', 'EPL' => 'Einsatzplan'];
/* bei der Einrichtung beobachtete Standard-IDs (werden bei Bedarf automatisch neu ermittelt) */
const ES_DEFAULT_IDS = ['menu' => ['TPL' => '2046671281', 'EPL' => '2046671282', 'LNW' => '2046671283', 'FLZ' => '2046671284'],
  'grid' => ['LNW' => 'ca510e40-b1b9-49b5-9794-926ba47176de', 'FLZ' => '25134b39-5fcb-417d-9d5d-8b353afb82c1', 'EPL' => '107095a9-d07f-4b87-b23e-222726451d0f'],
  'cal' => ['id' => '2137dba4-ff36-4ac4-8530-a33b1b3b1095', 'modulsicht' => '91817986-f15a-482d-9e64-cae0053c96d4']];

/* Mindestabstand zwischen zwei manuellen Abgleichen desselben Kontos (Minuten) */
function es_gap(): int { return defined('ES_MIN_GAP_MIN') ? max(0, (int)ES_MIN_GAP_MIN) : 15; }
function es_cfg(): array {
  $c = get_setting('easysoft', []); if (!is_array($c)) $c = [];
  return ['enabled' => !empty($c['enabled']), 'base' => (string)($c['base'] ?? ES_DEFAULT_BASE), 'days' => max(0, min(60, (int)($c['days'] ?? 14))),
    'cronKey' => (string)($c['cronKey'] ?? ''), 'ids' => is_array($c['ids'] ?? null) ? $c['ids'] : [], 'past' => max(7, min(400, (int)($c['past'] ?? 60))), 'future' => max(14, min(400, (int)($c['future'] ?? 180)))];
}
function es_base_ok(string $b): bool { $p = parse_url($b); return $p && (($p['scheme'] ?? '') === 'https' || (defined('ES_ALLOW_HTTP') && ES_ALLOW_HTTP && ($p['scheme'] ?? '') === 'http')) && !empty($p['host']) && empty($p['user']) && in_array($p['path'] ?? '', ['', '/'], true) && empty($p['query']); }
function es_http(string $m, string $url, array $h, ?string $body): array {
  if (function_exists('curl_init')) {
    $ch = curl_init($url); $rh = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$rh) { $t = trim($line); if ($t !== '') $rh[] = $t; return strlen($line); }]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException(preg_match('/unexpected eof|connection reset|timed out|could not resolve|failed to connect|empty reply/i', $err) ? 'easySoft ist gerade nicht erreichbar (der easySoft-Server hat die Verbindung abgebrochen). Das liegt nicht am Portal – bitte später erneut abgleichen.' : 'easySoft ist nicht erreichbar: ' . $err);
    return [$code, $rh, (string)$res];
  }
  $ctx = stream_context_create(['http' => ['method' => $m, 'header' => implode("\r\n", $h), 'content' => $body ?? '', 'timeout' => 40, 'ignore_errors' => true, 'follow_location' => 0]]);
  $res = @file_get_contents($url, false, $ctx); if ($res === false) throw new RuntimeException('easySoft ist nicht erreichbar.');
  $code = 0; $rh = []; foreach ($http_response_header ?? [] as $line) { if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $mm)) { $code = (int)$mm[1]; $rh = []; } else $rh[] = $line; }
  return [$code, $rh, $res];
}
final class EsClient {
  private string $base; private string $host; private array $jar = [];
  public function __construct(string $base) { $this->base = rtrim($base, '/'); $this->host = strtolower((string)parse_url($this->base, PHP_URL_HOST)); }
  public function req(string $m, string $path, array $h = [], ?string $body = null): array {
    $url = preg_match('#^https?://#i', $path) ? $path : $this->base . '/' . ltrim($path, '/');
    for ($i = 0; $i < 6; $i++) {
      if (strtolower((string)parse_url($url, PHP_URL_HOST)) !== $this->host || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== strtolower((string)parse_url($this->base, PHP_URL_SCHEME))) throw new RuntimeException('easySoft hat auf eine fremde Adresse umgeleitet – Abgleich abgebrochen.');
      $hdr = $h; $hdr[] = 'User-Agent: Mozilla/5.0 (Schulportal easySoft-Abgleich)'; $hdr[] = 'Accept-Language: de-DE,de;q=0.9';
      if ($this->jar) $hdr[] = 'Cookie: ' . implode('; ', array_map(function ($k, $v) { return $k . '=' . $v; }, array_keys($this->jar), $this->jar));
      [$code, $rh, $res] = es_http($m, $url, $hdr, $body);
      $loc = '';
      foreach ($rh as $line) {
        if (stripos($line, 'set-cookie:') === 0) { $c = trim(substr($line, 11)); [$kv] = explode(';', $c, 2); [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
          $k = trim($k); if ($k === '') continue; if (trim($v) === '' || stripos($c, 'expires=thu, 01 jan 1970') !== false) unset($this->jar[$k]); else $this->jar[$k] = trim($v); }
        elseif (stripos($line, 'location:') === 0) $loc = trim(substr($line, 9));
      }
      if ($code >= 300 && $code < 400 && $loc !== '') {
        $url = preg_match('#^https?://#i', $loc) ? $loc : (str_starts_with($loc, '/') ? $this->base . $loc : rtrim(dirname($url), '/') . '/' . $loc);
        $m = 'GET'; $body = null; $h = array_values(array_filter($h, function ($x) { return stripos($x, 'content-type:') !== 0; })); continue;
      }
      return [$code, $res, $url];
    }
    throw new RuntimeException('easySoft leitet zu oft um.');
  }
  public function json(string $path, string $jwt): array {
    $h = ['Accept: application/json, text/javascript, */*; q=0.01', 'X-Requested-With: XMLHttpRequest']; if ($jwt !== '') $h[] = 'Authorization: Bearer ' . $jwt;
    [$code, $res] = $this->req('GET', $path, $h);
    $j = json_decode($res, true);
    if ($code === 401 || $code === 403) throw new EsAuthError('easySoft verweigert den Zugriff (' . $code . ').');
    if ($code >= 400 || !is_array($j)) throw new RuntimeException('Unerwartete Antwort von easySoft (' . $code . ').');
    return $j;
  }
}
class EsAuthError extends RuntimeException {}
function es_input_value(string $html, string $name): string {
  if (preg_match('/<input[^>]*name=["\']' . preg_quote($name, '/') . '["\'][^>]*>/i', $html, $m) && preg_match('/value=["\']([^"\']*)["\']/i', $m[0], $v)) return html_entity_decode($v[1], ENT_QUOTES);
  return '';
}
function es_login(EsClient $c, string $user, string $pw): string {
  [$code, $html] = $c->req('GET', '/LS/LGN/Login');
  if ($code >= 400) throw new RuntimeException('Die easySoft-Anmeldeseite ist nicht erreichbar (' . $code . ').');
  $tok = es_input_value($html, '__RequestVerificationToken');
  $dec = html_entity_decode($html, ENT_QUOTES);
  $post = '/LS/LGN/Login'; if (preg_match('/loginPostUrl["\']?\s*:\s*["\']([^"\']+)["\']/i', $dec, $m)) $post = str_replace('\\/', '/', $m[1]);
  if (!str_starts_with($post, '/')) $post = '/LS/LGN/Login';
  $body = json_encode(['benutzername' => $user, 'kennwort' => $pw, 'angemeldetBleiben' => false, 'totp' => '', 'weiterleitungsUrl' => ''], JSON_UNESCAPED_UNICODE);
  [$code, $res] = $c->req('POST', $post, ['Content-Type: application/json', 'Accept: application/json, text/plain, */*', 'X-Requested-With: XMLHttpRequest', 'RequestVerificationToken: ' . $tok], $body);
  $j = json_decode($res, true);
  if (!is_array($j)) throw new RuntimeException('easySoft hat die Anmeldung nicht beantwortet (' . $code . '). Bitte später erneut versuchen.');
  $st = (int)($j['loginStatus'] ?? 0);
  if ($st === 1) throw new EsAuthError('easySoft: ' . (trim((string)($j['message'] ?? '')) ?: 'Benutzername oder Passwort falsch.'));
  if ($st === 3 || $st === 4) throw new EsAuthError('Dein easySoft-Konto verlangt eine Zwei-Faktor-Anmeldung – die automatische Übernahme ist damit nicht möglich.');
  if ($st === 5) throw new EsAuthError('easySoft verlangt, dass du dein Passwort änderst. Bitte melde dich einmal im easySoft-Portal an, ändere es dort und trage das neue Passwort hier ein.');
  if ($st !== 2) throw new RuntimeException('Unbekannte Antwort bei der easySoft-Anmeldung.');
  return (string)($j['targetUrl'] ?? '/LS/');
}
/* Seite laden → Menü-Links, JWT für die Daten-API und IDs der Datensichten */
function es_page(EsClient $c, string $path): array {
  [$code, $html, $url] = $c->req('GET', $path);
  if (stripos($url, '/LGN/Login') !== false) throw new EsAuthError('Die easySoft-Sitzung ist abgelaufen.');
  if ($code >= 400) throw new RuntimeException('easySoft-Seite nicht erreichbar (' . $code . ').');
  $jwt = ''; if (preg_match('/tokenManager\.init\(\s*["\'][^"\']*["\']\s*,\s*["\']([\w\-]+\.[\w\-]+\.[\w\-]+)["\']/', $html, $m)) $jwt = $m[1];
  preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $html, $u);
  $menu = []; if (preg_match_all('#/LS/(\d{5,12})/(TPL|LNW|FLZ|EPL)\b#', $html, $mm, PREG_SET_ORDER)) foreach ($mm as $x) $menu[$x[2]] = $menu[$x[2]] ?? $x[1];
  $modul = preg_match('/modulsicht(?:Guid)?["\']?\s*[:=]\s*["\']([0-9a-f\-]{36})/i', $html, $mg) ? strtolower($mg[1]) : '';
  return ['html' => $html, 'jwt' => $jwt, 'uuids' => array_values(array_unique(array_map('strtolower', $u[0] ?? []))), 'menu' => $menu, 'modulsicht' => $modul];
}
function es_rows(EsClient $c, array $pg, string $mod, array &$ids): array {
  $try = array_values(array_unique(array_filter(array_merge([$ids['grid'][$mod] ?? '', ES_DEFAULT_IDS['grid'][$mod] ?? ''], array_slice($pg['uuids'], 0, 25)))));
  $last = null;
  foreach ($try as $gid) {
    $rows = []; $skip = 0;
    try {
      do {
        $j = $c->json('/esAPI/EsGridDatensichtWebApi/Get?skip=' . $skip . '&take=500&requireTotalCount=true&id=' . rawurlencode($gid) . '&aktiverMenuepunktId=&modifier=LS&anzeigeModus=0&optionen=null', $pg['jwt']);
        if (!array_key_exists('data', $j) || !is_array($j['data'])) throw new RuntimeException('keine Datensicht');
        $rows = array_merge($rows, $j['data']); $skip += 500; $total = (int)($j['totalCount'] ?? count($rows));
      } while (count($rows) < $total && $skip < 5000 && $j['data']);
      $ids['grid'][$mod] = $gid; return $rows;
    } catch (RuntimeException $e) { $last = $e; }
  }
  throw new RuntimeException(ES_MODULES[$mod] . ': Daten konnten nicht gelesen werden' . ($last ? ' (' . $last->getMessage() . ')' : '') . '.');
}
function es_utc(string $localDate, string $time = '00:00:00'): string { $d = new DateTime($localDate . ' ' . $time, new DateTimeZone(ES_TZ)); $d->setTimezone(new DateTimeZone('UTC')); return $d->format('Y-m-d\TH:i:s\Z'); }
function es_calendar(EsClient $c, array $pg, array &$ids, string $from, string $to): array {
  $calIds = array_values(array_unique(array_filter([$ids['cal']['id'] ?? '', ES_DEFAULT_IDS['cal']['id']])));
  foreach ($pg['uuids'] as $u) if (count($calIds) < 6 && !in_array($u, $calIds, true) && $u !== $pg['modulsicht']) $calIds[] = $u;
  $mods = array_values(array_unique(array_filter([$pg['modulsicht'], $ids['cal']['modulsicht'] ?? '', ES_DEFAULT_IDS['cal']['modulsicht']])));
  $last = null;
  foreach ($calIds as $cid) foreach ($mods as $mid) {
    try {
      $out = [];
      for ($a = $from; $a <= $to; $a = date('Y-m-d', strtotime($a . ' +42 days'))) {
        $b = min($to, date('Y-m-d', strtotime($a . ' +41 days'))); $F = es_utc($a); $T = es_utc(date('Y-m-d', strtotime($b . ' +1 day')));
        $filter = json_encode([[[["ESI_TerminBis", ">=", $F], ["ESI_TerminVon", "<", $T]], "or", ["recurrenceRule", "startswith", "freq"], "or", [["ESI_TerminBis", $F], ["ESI_TerminVon", $F]]]]);
        $j = $c->json('/esAPI/EsCalendarWebApi/Get?id=' . rawurlencode($cid) . '&farbkennzeichnung=0&modulsichtGuid=' . rawurlencode($mid) . '&httproute=True&sort=%5B%5D&filter=' . rawurlencode($filter), $pg['jwt']);
        if (!array_key_exists('data', $j) || !is_array($j['data'])) throw new RuntimeException('kein Kalender');
        foreach ($j['data'] as $r) if (is_array($r)) $out[(string)($r['ESI_KEY'] ?? md5(json_encode($r)))] = $r;
      }
      $ids['cal'] = ['id' => $cid, 'modulsicht' => $mid]; return array_values($out);
    } catch (RuntimeException $e) { $last = $e; }
  }
  throw new RuntimeException('Stundenplan: Daten konnten nicht gelesen werden' . ($last ? ' (' . $last->getMessage() . ')' : '') . '.');
}
function es_clean(?string $v): string { return trim(preg_replace('/\s+/u', ' ', str_replace('¦', ' ', (string)$v))); }
function es_date(?string $v): string { return preg_match('/^(\d{4}-\d{2}-\d{2})/', (string)$v, $m) ? $m[1] : ''; }
function es_roman(string $s): int {
  if (!preg_match('/\bKS\s*([IVXLC]+|\d+)\b/i', $s, $m)) return 0; $r = strtoupper($m[1]); if (ctype_digit($r)) return (int)$r;
  $map = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100]; $n = 0;
  for ($i = 0; $i < strlen($r); $i++) { $v = $map[$r[$i]]; $nx = $i + 1 < strlen($r) ? $map[$r[$i + 1]] : 0; $n += $v < $nx ? -$v : $v; } return $n;
}
/* Feld per Namensbestandteilen finden (Spaltennamen sind in easySoft frei konfigurierbar) */
function es_f(array $r, array $needles, array $not = []) {
  foreach ($r as $k => $v) { $lk = mb_strtolower((string)$k); $ok = true; foreach ($needles as $n) if (!str_contains($lk, $n)) { $ok = false; break; } if ($ok) foreach ($not as $n) if (str_contains($lk, $n)) { $ok = false; break; } if ($ok) return $v; }
  return null;
}
function es_link_row(string $sid): ?array { return q1('SELECT * FROM es_links WHERE user_id = ?', [$sid]); }
/* Stundenplan geht immer in den Kurs-Stundenplan (für den ganzen Kurs sichtbar), nicht in den persönlichen Kalender */
function es_opts(array $l): array { $o = json_decode($l['opts'] ?? '{}', true) ?: []; $tt = $o['stundenplan'] ?? (($o['kurs'] ?? false) || ($o['kalender'] ?? true));
  return ['noten' => $o['noten'] ?? true, 'fehlzeiten' => $o['fehlzeiten'] ?? true, 'einsaetze' => false, 'stundenplan' => (bool)$tt, 'kalender' => false, 'kurs' => (bool)$tt]; }

/* ---------- Abgleich ---------- */
function es_sync(string $sid, ?string $pwOverride = null, ?string $userOverride = null): array {
  $cfg = es_cfg(); if (!$cfg['enabled'] || !es_base_ok($cfg['base'])) throw new RuntimeException('Die easySoft-Anbindung ist nicht eingerichtet.');
  $l = es_link_row($sid); $st = q1("SELECT * FROM users WHERE id = ? AND active = 1", [$sid]); if (!$st) throw new RuntimeException('Konto nicht gefunden.');
  $user = $userOverride ?? ($l['username'] ?? ''); $pw = $pwOverride ?? ($l ? ms_dec($l['pw']) : '');
  if ($user === '' || $pw === '') throw new EsAuthError('Bitte easySoft-Benutzername und Passwort hinterlegen.');
  $o = $l ? es_opts($l) : es_opts([]);
  /* Verwaltung: nur der Stundenplan (für den Kurs). Azubis im Modus „Persönliche Übersicht“: Noten, Fehlzeiten, Einsätze – den Stundenplan liefert das Verwaltungskonto */
  if ($st['role'] !== 'schueler') $o = ['noten' => false, 'fehlzeiten' => false, 'einsaetze' => false, 'stundenplan' => true, 'kalender' => false, 'kurs' => true];
  elseif (pm()) { $o['kurs'] = false; $o['stundenplan'] = false; }
  @set_time_limit(180);
  $c = new EsClient($cfg['base']); $ids = $cfg['ids'] + ['menu' => [], 'grid' => [], 'cal' => []];
  $target = es_login($c, $user, $pw);
  $start = es_page($c, $target ?: '/LS/');
  $menu = array_merge(ES_DEFAULT_IDS['menu'], $ids['menu'] ?: [], $start['menu']); $ids['menu'] = $menu;
  $res = ['noten' => null, 'fehlzeiten' => null, 'einsaetze' => null, 'kalender' => null, 'kurs' => null, 'warnings' => []];
  $data = [];
  /* v53: Einsatzpläne werden nicht mehr übernommen – die Einsatzliste wird nur noch für die Einsatznoten gelesen (Teil von „Noten“) */
  foreach (['LNW' => 'noten', 'FLZ' => 'fehlzeiten', 'EPL' => 'noten', 'TPL' => 'kalender'] as $mod => $opt) {
    if (!$o[$opt] && !($mod === 'TPL' && $o['kurs'])) continue;
    try {
      $pg = es_page($c, '/LS/' . $menu[$mod] . '/' . $mod . '/');
      if ($mod === 'TPL') $data[$mod] = es_calendar($c, $pg, $ids, date('Y-m-d', strtotime('-' . $cfg['past'] . ' days')), date('Y-m-d', strtotime('+' . $cfg['future'] . ' days')));
      else $data[$mod] = es_rows($c, $pg, $mod, $ids);
    } catch (EsAuthError $e) { throw $e; } catch (RuntimeException $e) { $res['warnings'][] = $e->getMessage(); }
  }
  $now = now_iso();
  db()->beginTransaction();
  try {
    if (isset($data['LNW'])) $res['noten'] = es_apply_grades($sid, $data['LNW']);
    if (isset($data['FLZ'])) $res['fehlzeiten'] = es_apply_absences($sid, $data['FLZ']);
    if (isset($data['EPL'])) { $eg = es_apply_placements($sid, $data['EPL']); if (is_array($res['noten'])) $res['noten']['einsatz'] = $eg['grades']; }
    if (isset($data['TPL']) && $o['kurs']) $res['kurs'] = es_apply_course($sid, $data['TPL'], $cfg);
    /* früher als private Kalendertermine übernommene Stunden entfernen */
    db()->exec("DELETE FROM events WHERE created_by = " . db()->quote($sid) . " AND source = 'easysoft'");
    if ($l) q('UPDATE es_links SET last_sync = ?, last_status = ?, last_counts = ? WHERE user_id = ?', [$now, $res['warnings'] ? 'teilweise' : 'ok', json_encode($res, JSON_UNESCAPED_UNICODE), $sid]);
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  $c2 = get_setting('easysoft', []); if (is_array($c2)) { $c2['ids'] = $ids; set_setting('easysoft', $c2); }
  return $res;
}
/* easySoft nutzt mehr KS als im Portal angelegt (z. B. KS IX) → fehlende KS ergänzen */
function es_ensure_ks(string $sid, int $max): void {
  $p = program_of_student($sid); $list = array_values($p['ks'] ?? []); if ($max <= count($list) || $max > 30) return;
  $rom = function ($n) { $o = ''; foreach (['X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $r => $v) while ($n >= $v) { $o .= $r; $n -= $v; } return $o; };
  for ($i = count($list) + 1; $i <= $max; $i++) $list[] = 'KS ' . $rom($i);
  $cfg = get_setting('program_cfg', []); if (!is_array($cfg)) $cfg = []; $c = is_array($cfg[$p['k']] ?? null) ? $cfg[$p['k']] : []; $c['ks'] = $list; $cfg[$p['k']] = $c; set_setting('program_cfg', $cfg); programs(true);
}
function fmt_de(string $d): string { return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d, $m) ? "$m[3].$m[2].$m[1]" : $d; }
function es_is_prax(string $t): bool {
  return (bool)preg_match('/praxis|praktisch|praxisanleitung|praxisbegleitung|praxisauftrag|einsatzbeurteilung|einsatzbewertung|beurteilung (des|im) (praxis)?einsatz|fremdeinsatz|pflichteinsatz|lernaufgabe/iu', $t);
}
function es_area_key(string $sid, string $text): string {
  $lt = mb_strtolower($text); if (trim($lt) === '') return '';
  foreach (program_of_student($sid)['areas'] ?? [] as $a) { $al = mb_strtolower((string)($a['n'] ?? $a['k'])); if ($al !== '' && mb_strlen($al) > 3 && str_contains($lt, $al)) return (string)$a['k']; }
  return '';
}
function es_apply_grades(string $sid, array $rows): array {
  $seen = []; $add = 0; $upd = 0; $maxKs = 0; $tomb = es_tomb($sid);
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $note = es_f($r, ['note'], ['wiederholung']); if (!is_numeric($note)) continue; $val = round((float)$note, 2); if ($val < 1 || $val > 6) continue;
    $xid = (string)(es_f($r, ['leistungsnachweisesid']) ?? es_f($r, ['esi_key']) ?? ''); if ($xid === '') $xid = md5(json_encode($r));
    $xid = 'es:' . strtolower($xid); $seen[] = $xid;
    $fach = es_clean(es_f($r, ['fach'], ['zeugnisfach', 'fachbez'])); $bez = es_clean(es_f($r, ['bezeichnung'])); $ks = es_roman($fach);
    $key = cut($fach !== '' ? $fach : ($bez !== '' ? $bez : 'Leistungsnachweis'), 80);
    $typ = cut(es_clean(es_f($r, ['typ'])) ?: 'Leistungsnachweis', 60);
    $w = es_f($r, ['faktor']); $w = is_numeric($w) ? max(0.1, min(10, (float)$w)) : 1.0;
    $date = es_date(es_f($r, ['datum'])) ?: date('Y-m-d');
    $doz = es_clean(es_f($r, ['dozent'])); $wdh = es_f($r, ['wiederholung']);
    $com = cut(trim(implode(' · ', array_filter([$fach !== '' ? $bez : '', $doz !== '' ? 'Dozent*in: ' . $doz : '', is_numeric($wdh) ? 'Wiederholung: ' . str_replace('.', ',', (string)round((float)$wdh, 1)) : '']))), 500);
    /* Praxisnoten erkennen: praktische Leistungen, Einsatz-/Praxisbeurteilungen, Praxisanleitungen … */
    $prax = es_is_prax($typ . ' ' . $fach . ' ' . $bez);
    if ($prax) { $pkey = es_area_key($sid, $bez . ' ' . $fach) ?: cut($bez !== '' ? $bez : ($fach !== '' ? $fach : 'Praxis'), 80);
      $vals = ['praxis', $sid, $pkey, $typ, $val, $w, $date, cut(trim(implode(' · ', array_filter([$fach, $bez !== $pkey ? $bez : '', is_numeric($wdh) ? 'Wiederholung: ' . str_replace('.', ',', (string)round((float)$wdh, 1)) : '']))), 500), cut($doz, 80), null, now_iso(), 0]; }
    else $vals = ['noten', $sid, $key, $typ, $val, $w, $date, $com, '', null, now_iso(), $ks];
    if (!$prax) $maxKs = max($maxKs, $ks);
    if (in_array($xid, $tomb, true) || q1('SELECT 1 FROM grades WHERE student_id = ? AND ext_id = ?', [$sid, 'es!' . substr($xid, 2)])) continue;
    $ex = q1('SELECT id FROM grades WHERE student_id = ? AND ext_id = ?', [$sid, $xid]);
    if ($ex) { q('UPDATE grades SET kind=?, student_id=?, gkey=?, type=?, value=?, weight=?, date=?, comment=?, assessor=?, by_id=?, updated=?, ks=? WHERE id = ?', array_merge($vals, [$ex['id']])); $upd++; }
    else { q('INSERT INTO grades (kind, student_id, gkey, type, value, weight, date, comment, assessor, by_id, updated, ks, ext_id, id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$xid, nid()])); $add++; }
  }
  if ($maxKs) es_ensure_ks($sid, $maxKs);
  $rm = 0; foreach (qa("SELECT id, ext_id FROM grades WHERE student_id = ? AND ext_id LIKE 'es:%'", [$sid]) as $g) if (!in_array($g['ext_id'], $seen, true)) { q('DELETE FROM grades WHERE id = ?', [$g['id']]); $rm++; }
  return ['added' => $add, 'updated' => $upd, 'removed' => $rm, 'total' => count($seen)];
}
function es_apply_absences(string $sid, array $rows): array {
  $seen = []; $add = 0; $upd = 0; $tomb = es_tomb($sid);
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $from = es_date(es_f($r, ['datum', 'von'])) ?: es_date(es_f($r, ['datum'])); if ($from === '') continue;
    $to = es_date(es_f($r, ['datum', 'bis'])) ?: $from; if ($to < $from) $to = $from;
    $xid = (string)(es_f($r, ['fehlzeit', 'esid']) ?? es_f($r, ['esi_key']) ?? ''); $xid = 'es:' . strtolower($xid !== '' ? $xid : md5(json_encode($r))); $seen[] = $xid;
    $ht = es_f($r, ['stunden', 'theorie']); $hp = es_f($r, ['stunden', 'praxis']); $ht = is_numeric($ht) ? (float)$ht : 0; $hp = is_numeric($hp) ? (float)$hp : 0;
    $hrs = $ht + $hp; if ($hrs <= 0) { $h = es_f($r, ['stunden']); $hrs = is_numeric($h) ? (float)$h : 0; }
    $area = $hp > 0 && $ht <= 0 ? 'Praxis' : 'Theorie';
    $grund = es_clean(es_f($r, ['grund']) ?? es_f($r, ['art'])); $lg = mb_strtolower($grund);
    if (str_contains($lg, 'unentsch')) $type = 'Unentschuldigt';
    elseif (str_contains($lg, 'krank') || $grund === '') $type = preg_match('/\bau\b|attest|bescheinig/u', $lg) ? 'Krank (mit AU)' : 'Krank';
    else $type = 'Entschuldigt';
    $tv = es_clean(es_f($r, ['uhrzeit', 'von'])); $tb = es_clean(es_f($r, ['uhrzeit', 'bis']));
    $note = cut(trim(implode(' · ', array_filter([$grund, $tv !== '' ? $tv . ($tb !== '' ? '–' . $tb : '') : '']))), 300);
    if (in_array($xid, $tomb, true) || q1('SELECT 1 FROM absences WHERE student_id = ? AND ext_id = ?', [$sid, 'es!' . substr($xid, 2)])) continue;
    $ex = q1('SELECT id FROM absences WHERE student_id = ? AND ext_id = ?', [$sid, $xid]);
    if ($ex) { q('UPDATE absences SET from_d = ?, to_d = ?, type = ?, area = ?, note = ?, hours = ?, updated = ? WHERE id = ?', [$from, $to, $type, $area, $note, $hrs, now_iso(), $ex['id']]); $upd++; }
    else { q("INSERT INTO absences (id, student_id, from_d, to_d, type, area, note, by_id, updated, status, hours, ext_id) VALUES (?,?,?,?,?,?,?,NULL,?,'confirmed',?,?)", [nid(), $sid, $from, $to, $type, $area, $note, now_iso(), $hrs, $xid]); $add++; }
  }
  $rm = 0; foreach (qa("SELECT id, ext_id FROM absences WHERE student_id = ? AND ext_id LIKE 'es:%'", [$sid]) as $a) if (!in_array($a['ext_id'], $seen, true)) { q('DELETE FROM absences WHERE id = ?', [$a['id']]); $rm++; }
  return ['added' => $add, 'updated' => $upd, 'removed' => $rm, 'total' => count($seen)];
}
/* v53: Aus der easySoft-Einsatzliste werden nur noch die Einsatznoten übernommen (als Praxisnote).
   Einsatzpläne legt jede*r selbst an; früher übernommene Einsätze bleiben unverändert stehen. */
function es_apply_placements(string $sid, array $rows): array {
  $gseen = []; $n = 0; $areas = program_of_student($sid)['areas'] ?? []; $tomb = es_tomb($sid);
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $from = es_date(es_f($r, ['datum', 'von']) ?? es_f($r, ['datumstart'])); $to = es_date(es_f($r, ['datum', 'bis']) ?? es_f($r, ['datumende'])); if ($from === '' || $to === '') continue;
    $xid = (string)(es_f($r, ['einsatzesid']) ?? es_f($r, ['einsatzwebid']) ?? ''); $xid = 'es:' . strtolower($xid !== '' ? $xid : md5($from . $to));
    $pn = es_f($r, ['note'], ['notiz', 'bemerk']) ?? es_f($r, ['beurteilung']) ?? es_f($r, ['bewertung']);
    if (is_string($pn)) $pn = str_replace(',', '.', trim($pn));
    if (!is_numeric($pn) || (float)$pn < 1 || (float)$pn > 6) continue;
    $bereich = es_clean(es_f($r, ['einsatzbereich', 'anzeigen']) ?? es_f($r, ['einsatzbereichbezeichnung']));
    $einr = es_clean(es_f($r, ['einsatzbereicheinrichtung']) ?? es_f($r, ['einrichtung']));
    $area = ''; $lb = mb_strtolower($bereich);
    if ($lb !== '') foreach ($areas as $a) { $al = mb_strtolower((string)($a['n'] ?? $a['k'])); if ($al !== '' && (str_contains($lb, $al) || str_contains($al, $lb))) { $area = $a['k']; break; } }
    $gx = 'esp:' . substr($xid, 3); $gseen[] = $gx;
    if (in_array($gx, $tomb, true) || q1('SELECT 1 FROM grades WHERE student_id = ? AND ext_id = ?', [$sid, 'esp!' . substr($gx, 4)])) continue;
    $gv = ['praxis', $sid, $area !== '' ? $area : cut($bereich !== '' ? $bereich : 'Praxiseinsatz', 80), 'Praxisbeurteilung (Einsatz)', round((float)$pn, 2), 1.0, $to, cut(trim(implode(' · ', array_filter([$bereich, $einr, fmt_de($from) . '–' . fmt_de($to)]))), 500), '', null, now_iso(), 0];
    $gex = q1('SELECT id FROM grades WHERE student_id = ? AND ext_id = ?', [$sid, $gx]);
    if ($gex) q('UPDATE grades SET kind=?, student_id=?, gkey=?, type=?, value=?, weight=?, date=?, comment=?, assessor=?, by_id=?, updated=?, ks=? WHERE id = ?', array_merge($gv, [$gex['id']]));
    else q('INSERT INTO grades (kind, student_id, gkey, type, value, weight, date, comment, assessor, by_id, updated, ks, ext_id, id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($gv, [$gx, nid()]));
    $n++;
  }
  foreach (qa("SELECT id, ext_id FROM grades WHERE student_id = ? AND ext_id LIKE 'esp:%'", [$sid]) as $g) if (!in_array($g['ext_id'], $gseen, true)) q('DELETE FROM grades WHERE id = ?', [$g['id']]);
  return ['grades' => $n];
}
/* Alle Hinweis-/Bemerkungsfelder eines easySoft-Termins (z. B. "Veranstaltung Hinweis für Teilnehmer") */
function es_hint(array $r): string {
  $out = [];
  foreach ($r as $k => $v) {
    if (!is_string($k) || !preg_match('/hinweis|bemerkung|anmerkung|information für/iu', $k) || preg_match('/^ESI_|guid|id$/i', $k) || !is_scalar($v)) continue;
    $t = es_clean(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ' ', (string)$v))); $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($t !== '' && !in_array($t, $out, true)) $out[] = $t;
  }
  return cut(implode(' · ', $out), 400);
}
function es_cal_item(array $r): ?array {
  $von = (string)($r['ESI_TerminVon'] ?? ''); $bis = (string)($r['ESI_TerminBis'] ?? ''); if (strlen($von) < 10) return null;
  $allday = !empty($r['ESI_TerminGanztaegig']);
  $title = es_clean($r['Veranstaltung Inhalt 1'] ?? '') ?: es_clean($r['Feiertag Bezeichnung'] ?? '') ?: es_clean($r['Praktische Unterweisung Inhalt'] ?? '') ?: es_clean($r['Termin Einsatzbereich Bezeichnung'] ?? '') ?: (es_clean($r['Fehlzeit Fehlgrund'] ?? '') !== '' ? 'Fehlzeit: ' . es_clean($r['Fehlzeit Fehlgrund']) : 'Unterricht');
  $inh2 = es_clean($r['Veranstaltung Inhalt 2'] ?? '');
  return ['key' => 'es:' . strtolower((string)($r['ESI_KEY'] ?? md5(json_encode($r)))), 'date' => substr($von, 0, 10), 'dateTo' => strlen($bis) >= 10 && substr($bis, 0, 10) > substr($von, 0, 10) ? substr($bis, 0, 10) : null,
    'start' => $allday ? '' : substr($von, 11, 5), 'end' => $allday ? '' : substr($bis, 11, 5), 'title' => cut($title . ($inh2 !== '' ? ' – ' . $inh2 : ''), 120),
    'teacher' => cut(es_clean($r['Termin Dozenten'] ?? ''), 80), 'room' => cut(es_clean($r['Termin Hauptraum'] ?? ''), 80), 'course' => es_clean($r['Kurs Belegungsgruppe'] ?? ''),
    'hint' => es_hint($r), 'holiday' => es_clean($r['Feiertag Bezeichnung'] ?? '') !== '', 'lesson' => (int)($r['ESI_TermintypId'] ?? 1) === 1 && es_clean($r['Veranstaltung Inhalt 1'] ?? '') !== ''];
}
function es_apply_calendar(string $sid, array $rows, array $cfg): array {
  $seen = []; $add = 0; $upd = 0;
  foreach ($rows as $r) {
    $x = is_array($r) ? es_cal_item($r) : null; if (!$x) continue; $seen[] = $x['key'];
    $note = cut(trim(implode(' · ', array_filter([$x['teacher'] !== '' ? 'Dozent*in: ' . $x['teacher'] : '', $x['course'], $x['hint']]))), 500);
    $vals = [$x['title'], $x['holiday'] ? 'Ferien / frei' : 'Veranstaltung', $x['date'], $x['dateTo'], $x['start'], $x['end'], $x['room'], $note];
    $ex = q1("SELECT id FROM events WHERE created_by = ? AND source = 'easysoft' AND ext_id = ?", [$sid, $x['key']]);
    if ($ex) { q('UPDATE events SET title=?, type=?, date=?, date_to=?, start=?, end_t=?, location=?, note=? WHERE id = ?', array_merge($vals, [$ex['id']])); $upd++; }
    else { q("INSERT INTO events (title, type, date, date_to, start, end_t, location, note, id, team_id, scope, busy, created_by, created, source, ext_id) VALUES (?,?,?,?,?,?,?,?,?,NULL,'private',0,?,?,'easysoft',?)", array_merge($vals, [nid(), $sid, now_iso(), $x['key']])); $add++; }
  }
  $from = date('Y-m-d', strtotime('-' . $cfg['past'] . ' days')); $to = date('Y-m-d', strtotime('+' . $cfg['future'] . ' days')); $rm = 0;
  foreach (qa("SELECT id, ext_id FROM events WHERE created_by = ? AND source = 'easysoft' AND COALESCE(date_to, date) >= ? AND date <= ?", [$sid, $from, $to]) as $e) if (!in_array($e['ext_id'], $seen, true)) { q('DELETE FROM events WHERE id = ?', [$e['id']]); $rm++; }
  return ['added' => $add, 'updated' => $upd, 'removed' => $rm, 'total' => count($seen)];
}
function es_min(string $t): int { return preg_match('/^(\d{1,2}):(\d{2})/', $t, $m) ? (int)$m[1] * 60 + (int)$m[2] : -1; }
/* Unterricht in den Kurs-Stundenplan übertragen (Stunden des Portals, die zu mindestens der Hälfte belegt sind) */
function es_apply_course(string $sid, array $rows, array $cfg): array {
  $teams = pm() ? qa('SELECT id, name FROM teams WHERE id = ?', [pm_course()]) : qa('SELECT t.id, t.name FROM teams t JOIN team_members m ON m.team_id = t.id WHERE m.user_id = ?', [$sid]); if (!$teams) return ['added' => 0, 'removed' => 0, 'note' => 'kein Kurs'];
  $norm = function ($s) { return preg_replace('/\s+/', '', mb_strtolower($s)); };
  $sl = slots(); $add = 0; $byTeam = []; $blocks = []; $lost = 0;
  foreach ($rows as $r) {
    $x = is_array($r) ? es_cal_item($r) : null; if (!$x || !$x['lesson'] || $x['start'] === '' || $x['dateTo']) continue;
    $blocks[$x['start'] . '-' . $x['end']] = [$x['start'], $x['end']];
    $team = $teams[0]; foreach ($teams as $t) if ($x['course'] !== '' && str_contains($norm($x['course']), $norm($t['name']))) { $team = $t; break; }
    $dt = new DateTime($x['date']); $wd = (int)$dt->format('N') - 1; if ($wd > 4) continue; $week = $dt->format('o-\WW');
    $a = es_min($x['start']); $b = es_min($x['end']); if ($a < 0 || $b <= $a) continue;
    $cov = 0; foreach ($sl as $i => $s) { $sa = es_min($s[0]); $sb = es_min($s[1]); $ov = min($b, $sb) - max($a, $sa); if ($sb > $sa && $ov * 2 >= $sb - $sa) { $byTeam[$team['id']][$week . '|' . $wd . '|' . $i] = $x; $cov += max(0, $ov); } }
    if ($cov < ($b - $a) * 0.9) $lost++;
  }
  $from = date('Y-m-d', strtotime('-' . $cfg['past'] . ' days')); $to = date('Y-m-d', strtotime('+' . $cfg['future'] . ' days'));
  $w1 = (new DateTime($from))->format('o-\WW'); $w2 = (new DateTime($to))->format('o-\WW'); $rm = 0; $skip = 0;
  foreach ($teams as $t) {
    $rm += db()->exec("DELETE FROM timetable WHERE team_id = " . db()->quote($t['id']) . " AND ext_id LIKE 'es:%' AND week >= " . db()->quote($w1) . " AND week <= " . db()->quote($w2));
    foreach ($byTeam[$t['id']] ?? [] as $k => $x) {
      [$week, $wd, $slot] = explode('|', $k);
      if (q1('SELECT 1 FROM timetable WHERE team_id = ? AND week = ? AND day = ? AND slot = ?', [$t['id'], $week, (int)$wd, (int)$slot])) { $skip++; continue; }
      q("INSERT INTO timetable (id, team_id, day, slot, subject, teacher_id, room, note, week, status, color, unit_id, ext_teacher, ext_id) VALUES (?,?,?,?,?,NULL,?,?,?,'','',NULL,?,?)",
        [nid(), $t['id'], (int)$wd, (int)$slot, cut($x['title'], 80), cut($x['room'], 40), $x['hint'], $week, $x['teacher'], $x['key']]); $add++;
    }
  }
  $res = ['added' => $add, 'replaced' => $rm, 'skipped' => $skip];
  if ($lost) $res['slotSuggest'] = es_slot_suggest(array_values($blocks));
  return $res;
}
/* Stundenzeiten aus den easySoft-Unterrichtsblöcken ableiten (Doppelstunden werden geteilt) */
function es_slot_suggest(array $blocks): array {
  $fmt = function ($m) { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }; $parts = [];
  foreach ($blocks as [$a, $b]) { $x = es_min($a); $y = es_min($b); if ($x < 0 || $y <= $x) continue;
    if ($y - $x >= 80) { $h = intdiv($y - $x, 2); $parts[] = [$x, $x + $h]; $parts[] = [$x + $h, $y]; } else $parts[] = [$x, $y]; }
  usort($parts, function ($p, $q) { return $p[0] <=> $q[0] ?: $p[1] <=> $q[1]; }); $out = []; $end = -1;
  foreach ($parts as $p) { if ($p[0] < $end) continue; $out[] = [$fmt($p[0]), $fmt($p[1])]; $end = $p[1]; if (count($out) >= 14) break; }
  return $out;
}
function es_info(string $sid): ?array {
  $l = es_link_row($sid); if (!$l) return null;
  return ['username' => $l['username'], 'lastSync' => $l['last_sync'], 'status' => $l['last_status'], 'counts' => json_decode($l['last_counts'] ?: 'null', true), 'opts' => es_opts($l), 'setBy' => $l['set_by']];
}
function es_target(array $u, array $in): string {
  $sid = s($in, 'studentId', 32);
  if ($sid === '' || $sid === $u['id']) { if ($u['role'] !== 'schueler' && !is_super($u)) fail('Die easySoft-Verbindung gehört zu einem Schüler*innen-Konto.'); return $u['id']; }
  if (!can($u, 'users_manage')) fail('Dafür fehlt dir die Berechtigung.', 403);
  return student_or_fail($sid)['id'];
}

function ms_redirect_uri(): string {
  $c = ms_cfg(); if (!empty($c['redirect'])) return $c['redirect'];
  $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
  return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/ms-callback.php';
}
function ms_scopes(): string {
  $c = ms_cfg(); $f = $c['features'] ?? []; $s = ['openid', 'profile', 'email', 'offline_access', 'User.Read'];
  if (!empty($f['calendar']) || !empty($f['teams'])) $s[] = 'Calendars.ReadWrite';
  if (!empty($f['mail'])) $s[] = 'Mail.Send';
  if (!empty($f['channels'])) array_push($s, 'Team.ReadBasic.All', 'Channel.ReadBasic.All', 'ChannelMessage.Send');
  if (!empty($f['files'])) array_push($s, 'Files.Read.All', 'Team.ReadBasic.All');
  $s = array_values(array_unique($s));
  return implode(' ', $s);
}
function http_req(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 25): array {
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException('Verbindung zu Microsoft fehlgeschlagen: ' . $err);
    return [$code, (string)$res];
  }
  $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true]]);
  $res = @file_get_contents($url, false, $ctx); if ($res === false) throw new RuntimeException('Verbindung zu Microsoft fehlgeschlagen.');
  $code = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
  return [$code, $res];
}
function ms_token_req(array $params): array {
  $c = ms_cfg();
  $params += ['client_id' => $c['clientId'], 'client_secret' => ms_dec($c['secret'] ?? '')];
  [$code, $res] = http_req('POST', MS_LOGIN_BASE . '/' . rawurlencode($c['tenant']) . '/oauth2/v2.0/token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query($params));
  $j = json_decode($res, true);
  if ($code >= 400 || !is_array($j) || empty($j['access_token'])) {
    $d = is_array($j) ? (string)($j['error_description'] ?? $j['error'] ?? '') : ''; $d = trim(explode("\n", $d)[0]);
    throw new RuntimeException('Microsoft hat die Anmeldung abgelehnt' . ($d !== '' ? ': ' . mb_substr($d, 0, 240) : '.'));
  }
  return $j;
}
function ms_save_tokens(string $uid, string $oid, string $upn, array $t): void {
  $old = q1('SELECT * FROM ms_links WHERE user_id = ?', [$uid]);
  $prev = $old ? (json_decode(ms_dec($old['tok']), true) ?: []) : [];
  $tok = ms_enc(json_encode(['a' => $t['access_token'], 'r' => $t['refresh_token'] ?? ($prev['r'] ?? '')]));
  $exp = time() + max(60, (int)($t['expires_in'] ?? 3600)) - 90;
  if ($old) q('UPDATE ms_links SET oid = ?, upn = ?, tok = ?, expires = ? WHERE user_id = ?', [$oid, $upn, $tok, $exp, $uid]);
  else q('INSERT INTO ms_links (user_id, oid, upn, tok, expires, created) VALUES (?,?,?,?,?,?)', [$uid, $oid, $upn, $tok, $exp, now_iso()]);
}
function ms_access(string $uid): string {
  $l = q1('SELECT * FROM ms_links WHERE user_id = ?', [$uid]); if (!$l) throw new RuntimeException('Kein Microsoft-Konto verbunden. Bitte im Profil verbinden.');
  $t = json_decode(ms_dec($l['tok']), true) ?: [];
  if (!empty($t['a']) && (int)$l['expires'] > time()) return $t['a'];
  if (empty($t['r'])) throw new RuntimeException('Die Microsoft-Verbindung ist abgelaufen. Bitte im Profil neu verbinden.');
  try { $n = ms_token_req(['grant_type' => 'refresh_token', 'refresh_token' => $t['r'], 'scope' => ms_scopes()]); }
  catch (RuntimeException $e) { q("UPDATE ms_links SET tok = '' WHERE user_id = ?", [$uid]); throw new RuntimeException('Die Microsoft-Verbindung ist abgelaufen. Bitte im Profil neu verbinden.'); }
  ms_save_tokens($uid, $l['oid'], $l['upn'], $n); return $n['access_token'];
}
function graph(string $uid, string $method, string $path, $body = null, array $hdr = []) {
  $url = preg_match('#^https?://#', $path) ? $path : MS_GRAPH_BASE . $path;
  $h = array_merge(['Authorization: Bearer ' . ms_access($uid), 'Accept: application/json'], $hdr);
  if ($body !== null) $h[] = 'Content-Type: application/json';
  [$code, $res] = http_req($method, $url, $h, $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE));
  $j = $res === '' ? [] : json_decode($res, true);
  if ($code >= 400) { $m = is_array($j) ? (string)($j['error']['message'] ?? '') : ''; throw new RuntimeException('Microsoft Graph (' . $code . ')' . ($m !== '' ? ': ' . mb_substr($m, 0, 200) : '')); }
  return is_array($j) ? $j : [];
}
function ms_dt(string $date, string $time): string { return $date . 'T' . ($time !== '' ? $time : '00:00') . ':00'; }
const MS_TZ = 'W. Europe Standard Time';
/* Outlook-Kalender → Portal (nur belegte Zeiten) */
function ms_sync(string $uid): array {
  $u = q1('SELECT * FROM users WHERE id = ?', [$uid]); if (!$u) return ['added' => 0, 'updated' => 0, 'removed' => 0];
  $from = date('Y-m-d', strtotime('-7 days')); $to = date('Y-m-d', strtotime('+84 days'));
  $url = '/me/calendarView?startDateTime=' . $from . 'T00:00:00&endDateTime=' . $to . 'T23:59:59&$select=id,subject,start,end,isAllDay,showAs,isCancelled,location,onlineMeeting,sensitivity&$top=200&$orderby=start/dateTime';
  $hdr = ['Prefer: outlook.timezone="Europe/Berlin"']; $items = []; $pages = 0;
  while ($url && $pages++ < 15) { $j = graph($uid, 'GET', $url, null, $hdr); foreach ($j['value'] ?? [] as $e) $items[] = $e; $url = $j['@odata.nextLink'] ?? ''; }
  $pushed = qcol("SELECT ext_id FROM events WHERE created_by = ? AND source = 'push' AND ext_id IS NOT NULL", [$uid]);
  $busyFlag = $u['role'] === 'schueler' ? 0 : 1; $seen = []; $add = 0; $upd = 0;
  foreach ($items as $e) {
    $xid = (string)($e['id'] ?? ''); if ($xid === '' || in_array($xid, $pushed, true) || !empty($e['isCancelled'])) continue;
    if (in_array($e['showAs'] ?? 'busy', ['free', 'workingElsewhere'], true)) continue;
    $sd = substr((string)($e['start']['dateTime'] ?? ''), 0, 16); $ed = substr((string)($e['end']['dateTime'] ?? ''), 0, 16); if (strlen($sd) < 10) continue;
    $date = substr($sd, 0, 10);
    if (!empty($e['isAllDay'])) { $last = date('Y-m-d', strtotime(substr($ed, 0, 10) . ' -1 day')); $dateTo = $last > $date ? $last : null; $st = ''; $en = ''; }
    else { $st = substr($sd, 11, 5); $en = substr($ed, 11, 5); $dateTo = substr($ed, 0, 10) > $date ? substr($ed, 0, 10) : null; if ($dateTo === null && $en <= $st) $en = ''; }
    $title = cut(trim((string)($e['subject'] ?? '')) ?: 'Termin', 120); if (($e['sensitivity'] ?? '') === 'private') $title = 'Privater Termin';
    $join = (string)($e['onlineMeeting']['joinUrl'] ?? '');
    $vals = [$title, $join !== '' ? 'Meeting / Besprechung' : 'Sonstiges', $date, $dateTo, $st, $en, cut((string)($e['location']['displayName'] ?? ''), 80), $busyFlag, $join];
    $seen[] = $xid;
    $ex = q1("SELECT id FROM events WHERE created_by = ? AND source = 'ms' AND ext_id = ?", [$uid, $xid]);
    if ($ex) { q('UPDATE events SET title=?, type=?, date=?, date_to=?, start=?, end_t=?, location=?, busy=?, online_url=? WHERE id = ?', array_merge($vals, [$ex['id']])); $upd++; }
    else { q("INSERT INTO events (title, type, date, date_to, start, end_t, location, busy, online_url, id, team_id, scope, note, created_by, created, source, ext_id) VALUES (?,?,?,?,?,?,?,?,?,?,NULL,'private','Aus Outlook übernommen',?,?,'ms',?)", array_merge($vals, [nid(), $uid, now_iso(), $xid])); $add++; }
  }
  $old = qa("SELECT id, ext_id FROM events WHERE created_by = ? AND source = 'ms' AND COALESCE(date_to, date) >= ? AND date <= ?", [$uid, $from, $to]); $rm = 0;
  foreach ($old as $o) if (!in_array($o['ext_id'], $seen, true)) { q('DELETE FROM events WHERE id = ?', [$o['id']]); $rm++; }
  q('UPDATE ms_links SET last_sync = ? WHERE user_id = ?', [now_iso(), $uid]);
  return ['added' => $add, 'updated' => $upd, 'removed' => $rm];
}
/* Portal-Termin → Outlook (optional als Teams-Besprechung) */
function ms_push_event(array $u, string $eventId, bool $teams): array {
  $e = q1('SELECT * FROM events WHERE id = ?', [$eventId]); if (!$e) throw new RuntimeException('Termin nicht gefunden.');
  $allDay = $e['start'] === ''; $endDate = $e['date_to'] ?: $e['date'];
  if ($allDay) { $start = ms_dt($e['date'], ''); $end = ms_dt(date('Y-m-d', strtotime($endDate . ' +1 day')), ''); }
  else { $start = ms_dt($e['date'], $e['start']); $endT = $e['end_t'] !== '' ? $e['end_t'] : date('H:i', strtotime('2000-01-01 ' . $e['start'] . ' +1 hour')); $end = ms_dt($endDate, $endT); }
  $att = [];
  if ($e['scope'] === 'team' && $e['team_id']) foreach (qa("SELECT u.name, u.email FROM team_members tm JOIN users u ON u.id = tm.user_id WHERE tm.team_id = ? AND u.active = 1 AND u.id <> ? AND u.email <> ''", [$e['team_id'], $u['id']]) as $r)
    if (filter_var($r['email'], FILTER_VALIDATE_EMAIL) && count($att) < 250) $att[] = ['emailAddress' => ['address' => $r['email'], 'name' => $r['name']], 'type' => 'required'];
  $body = ['subject' => $e['title'], 'body' => ['contentType' => 'text', 'content' => trim($e['note'] . "\n\n– erstellt mit Lumen")], 'start' => ['dateTime' => $start, 'timeZone' => MS_TZ], 'end' => ['dateTime' => $end, 'timeZone' => MS_TZ],
    'isAllDay' => $allDay, 'showAs' => (int)$e['busy'] ? 'busy' : 'free', 'location' => ['displayName' => $e['location']]];
  if ($att) $body['attendees'] = $att;
  if ($teams) { $body['isOnlineMeeting'] = true; $body['onlineMeetingProvider'] = 'teamsForBusiness'; }
  $r = ($e['ext_id'] && $e['source'] === 'push') ? graph($u['id'], 'PATCH', '/me/events/' . rawurlencode($e['ext_id']), $body) : graph($u['id'], 'POST', '/me/events', $body);
  $join = (string)($r['onlineMeeting']['joinUrl'] ?? $e['online_url'] ?? '');
  q("UPDATE events SET ext_id = ?, source = 'push', online_url = ? WHERE id = ?", [(string)($r['id'] ?? $e['ext_id']), $join, $eventId]);
  return ['joinUrl' => $join, 'invited' => count($att)];
}
function ms_me_info(array $u): array {
  if (pm() && !is_super($u)) return ['features' => []]; /* Persönliche Übersicht: nur die Verwaltung verbindet Microsoft 365 */
  $f = []; foreach (MS_FEATURES as $k) if (ms_feature($k)) $f[] = $k;
  if (!$f) return ['features' => []];
  $l = q1('SELECT upn, last_sync, tok FROM ms_links WHERE user_id = ?', [$u['id']]);
  return ['features' => $f, 'linked' => (bool)$l, 'upn' => $l['upn'] ?? '', 'lastSync' => $l['last_sync'] ?? null, 'expired' => $l && $l['tok'] === ''];
}
/* ===== Microsoft 365: ausgewählte OneDrive-/Teams-Dateien automatisch in einen Kurs übernehmen (nur Verwaltungskonto) ===== */
function ms_fs_cfg(): array { $c = get_setting('ms_filesync', []); if (!is_array($c)) $c = []; return ['teamId' => (string)($c['teamId'] ?? ''), 'owner' => (string)($c['owner'] ?? ''), 'items' => is_array($c['items'] ?? null) ? $c['items'] : [], 'lastSync' => $c['lastSync'] ?? null, 'last' => $c['last'] ?? null]; }
function ms_fs_item(array $x): array { return ['id' => (string)($x['id'] ?? ''), 'name' => (string)($x['name'] ?? ''), 'folder' => isset($x['folder']), 'size' => (int)($x['size'] ?? 0), 'modified' => (string)($x['lastModifiedDateTime'] ?? ''), 'driveId' => (string)($x['parentReference']['driveId'] ?? '')]; }
function ms_fs_children(string $uid, string $drive, string $item): array {
  $url = '/drives/' . rawurlencode($drive) . ($item === '' || $item === 'root' ? '/root' : '/items/' . rawurlencode($item)) . '/children?$top=200&$select=id,name,folder,file,size,lastModifiedDateTime,eTag,parentReference,@microsoft.graph.downloadUrl';
  $out = []; $n = 0; while ($url && $n++ < 10) { $j = graph($uid, 'GET', $url); foreach ($j['value'] ?? [] as $x) $out[] = $x; $url = $j['@odata.nextLink'] ?? ''; } return $out;
}
function ms_fs_sync(): array {
  $c = ms_fs_cfg(); $uid = $c['owner'];
  if ($uid === '' || !$c['items']) return ['files' => 0, 'added' => 0, 'updated' => 0, 'removed' => 0];
  $team = q1('SELECT id FROM teams WHERE id = ?', [$c['teamId']]); if (!$team) throw new RuntimeException('Der Ziel-Kurs existiert nicht mehr.');
  @set_time_limit(600); $tid = $team['id']; $seenF = []; $seenD = []; $st = ['files' => 0, 'added' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => 0]; $budget = 800;
  $folderFor = function (string $key, string $name, ?string $parent) use ($tid, $uid, &$seenD) {
    $seenD[] = $key; $f = q1('SELECT id, name, parent_id FROM folders WHERE team_id = ? AND ms_item = ?', [$tid, $key]);
    if ($f) { if ($f['name'] !== $name || ($f['parent_id'] ?? null) !== $parent) q('UPDATE folders SET name = ?, parent_id = ? WHERE id = ?', [$name, $parent, $f['id']]); return $f['id']; }
    $id = nid(); q('INSERT INTO folders (id, team_id, parent_id, name, created_by, created, ms_item) VALUES (?,?,?,?,?,?,?)', [$id, $tid, $parent, cut($name, 120), $uid, now_iso(), $key]); return $id;
  };
  $fileSync = function (array $x, ?string $folder) use ($tid, $uid, &$seenF, &$st) {
    $drive = (string)($x['parentReference']['driveId'] ?? ''); $key = $drive . ':' . $x['id']; $seenF[] = $key; $st['files']++;
    $etag = (string)($x['eTag'] ?? ($x['lastModifiedDateTime'] ?? '')); $name = cut(trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', (string)$x['name'])), 200) ?: 'datei';
    $ex = q1('SELECT * FROM files WHERE team_id = ? AND ms_item = ?', [$tid, $key]);
    if ($ex && $ex['ms_etag'] === $etag) { if ($ex['name'] !== $name || ($ex['folder_id'] ?? null) !== $folder) q('UPDATE files SET name = ?, folder_id = ? WHERE id = ?', [$name, $folder, $ex['id']]); return; }
    if ((int)($x['size'] ?? 0) > MAX_UPLOAD_MB * 1048576) { $st['skipped']++; return; }
    $dl = (string)($x['@microsoft.graph.downloadUrl'] ?? '');
    if ($dl === '') { $m = graph($uid, 'GET', '/drives/' . rawurlencode($drive) . '/items/' . rawurlencode($x['id']) . '?$select=id,@microsoft.graph.downloadUrl'); $dl = (string)($m['@microsoft.graph.downloadUrl'] ?? ''); }
    if ($dl === '' || !preg_match('#^https://#i', $dl) && !(defined('MS_GRAPH_BASE') && str_starts_with($dl, preg_replace('#/v1\.0$#', '', MS_GRAPH_BASE)))) { $st['skipped']++; return; }
    [$code, $bin] = http_req('GET', $dl, [], null, 120); if ($code >= 400) { $st['skipped']++; return; }
    $stored = bin2hex(random_bytes(16)); file_put_contents(DATA_DIR . '/files/' . $stored, $bin);
    $mime = 'application/octet-stream'; if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, DATA_DIR . '/files/' . $stored) ?: $mime; finfo_close($fi); }
    if ($ex) { @unlink(DATA_DIR . '/files/' . basename($ex['stored'])); q('UPDATE files SET name = ?, folder_id = ?, size = ?, mime = ?, stored = ?, date = ?, ms_etag = ? WHERE id = ?', [$name, $folder, strlen($bin), $mime, $stored, now_iso(), $etag, $ex['id']]); $st['updated']++; }
    else { q('INSERT INTO files (id, team_id, folder_id, uploader_id, name, size, mime, stored, date, ms_item, ms_etag) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [nid(), $tid, $folder, $uid, $name, strlen($bin), $mime, $stored, now_iso(), $key, $etag]); $st['added']++; }
  };
  $walk = function (string $drive, string $item, ?string $folder, int $depth) use (&$walk, $uid, $folderFor, $fileSync, &$budget) {
    if ($depth > 5) return;
    foreach (ms_fs_children($uid, $drive, $item) as $x) { if ($budget-- <= 0) return;
      if (isset($x['folder'])) { $fid = $folderFor($drive . ':' . $x['id'], (string)$x['name'], $folder); $walk($drive, (string)$x['id'], $fid, $depth + 1); }
      elseif (isset($x['file'])) $fileSync($x, $folder); }
  };
  foreach ($c['items'] as $it) {
    $drive = (string)($it['driveId'] ?? ''); $iid = (string)($it['id'] ?? ''); if ($drive === '' || $iid === '') continue;
    $x = graph($uid, 'GET', '/drives/' . rawurlencode($drive) . '/items/' . rawurlencode($iid) . '?$select=id,name,folder,file,size,lastModifiedDateTime,eTag,parentReference,@microsoft.graph.downloadUrl');
    if (isset($x['folder'])) { $fid = $folderFor($drive . ':' . $x['id'], (string)$x['name'], null); $walk($drive, (string)$x['id'], $fid, 1); }
    elseif (isset($x['file'])) $fileSync($x, null);
  }
  foreach (qa("SELECT id, ms_item, stored FROM files WHERE team_id = ? AND ms_item IS NOT NULL AND ms_item <> ''", [$tid]) as $f) if (!in_array($f['ms_item'], $seenF, true)) { @unlink(DATA_DIR . '/files/' . basename($f['stored'])); q('DELETE FROM files WHERE id = ?', [$f['id']]); $st['removed']++; }
  foreach (qa("SELECT id, ms_item FROM folders WHERE team_id = ? AND ms_item IS NOT NULL AND ms_item <> ''", [$tid]) as $f) if (!in_array($f['ms_item'], $seenD, true) && !q1('SELECT 1 FROM files WHERE folder_id = ?', [$f['id']])) q('DELETE FROM folders WHERE id = ?', [$f['id']]);
  return $st;
}
function ms_fs_run(): array {
  try { $r = ms_fs_sync(); $c = get_setting('ms_filesync', []); $c['lastSync'] = now_iso(); $c['last'] = $r; set_setting('ms_filesync', $c); return $r; }
  catch (RuntimeException $e) { $c = get_setting('ms_filesync', []); $c['last'] = ['error' => $e->getMessage()]; set_setting('ms_filesync', $c); throw $e; }
}

function ms_back(string $q): void { header('Location: ./?' . $q); exit; }
function get_setting(string $k, $default) { $r = q1('SELECT value FROM settings WHERE key = ?', [$k]); if (!$r) return $default; $v = json_decode($r['value'], true); return $v === null ? $default : $v; }
function set_setting(string $k, $v): void { q('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]); }
function slots(): array { return get_setting('slots', DEFAULT_SLOTS); }
function abs_rules(): array { $r = get_setting('absence_rules', []); return ['default' => $r['default'] ?? null, 'teams' => (object)($r['teams'] ?? [])]; }
function ini_bytes(string $k): int {
  $v = trim((string)ini_get($k)); if ($v === '' || $v === '0' || $v === '-1') return 0;
  $n = (float)$v; $u = strtolower(substr($v, -1));
  if ($u === 'g') $n *= 1073741824; elseif ($u === 'm') $n *= 1048576; elseif ($u === 'k') $n *= 1024;
  return (int)$n;
}
/* Tatsächliches Upload-Limit = Minimum aus config.php und PHP-Einstellungen des Servers */
function upload_limit(): int {
  $lim = MAX_UPLOAD_MB * 1048576;
  foreach (['upload_max_filesize', 'post_max_size'] as $k) { $b = ini_bytes($k); if ($b > 0) $lim = min($lim, $k === 'post_max_size' ? max(0, $b - 65536) : $b); }
  return $lim;
}
function folder_in_team(string $folderId, string $teamId): ?array {
  if ($folderId === '') return null;
  $f = q1('SELECT * FROM folders WHERE id = ? AND team_id = ?', [$folderId, $teamId]);
  if (!$f) fail('Ordner nicht gefunden.', 404);
  return $f;
}
function folder_tree_ids(string $rootId): array {
  $ids = [$rootId]; $queue = [$rootId];
  while ($queue) { $kids = qcol('SELECT id FROM folders WHERE parent_id = ?', [array_shift($queue)]); foreach ($kids as $k) { $ids[] = $k; $queue[] = $k; } }
  return $ids;
}
function valid_rule($r): array {
  if (!is_array($r)) fail('Ungültige Regel.');
  $o = [];
  foreach (['theoryDays' => 'Theorie-Tage', 'practiceDays' => 'Praxis-Tage'] as $k => $l) { $n = (int)($r[$k] ?? 0); if ($n < 0 || $n > 3000) fail($l . ': ungültiger Wert.'); $o[$k] = $n; }
  foreach (['theoryPct' => 'Theorie-Prozent', 'practicePct' => 'Praxis-Prozent'] as $k => $l) { $n = round((float)($r[$k] ?? 0), 1); if ($n < 0 || $n > 100) fail($l . ' muss zwischen 0 und 100 liegen.'); $o[$k] = $n; }
  return $o;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function q1(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function qa(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function qcol(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(PDO::FETCH_COLUMN); }
function inq(array $ids): string { return $ids ? implode(',', array_fill(0, count($ids), '?')) : "''"; }

/* ---------- Hilfen ---------- */
function nid(): string { return bin2hex(random_bytes(8)); }
function now_iso(): string { $t = microtime(true); $s = (int)floor($t); return gmdate('Y-m-d\TH:i:s', $s) . sprintf('.%03dZ', min(999, (int)(($t - $s) * 1000))); }
function cut(string $s, int $max): string { return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max); }
function s(array $in, string $k, int $max = 200, string $label = ''): string {
  $v = (isset($in[$k]) && is_scalar($in[$k])) ? trim((string)$in[$k]) : '';
  $v = cut(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '', $max);
  if ($label !== '' && $v === '') fail($label . ' fehlt.');
  return $v;
}
function d(array $in, string $k, string $label): string {
  $v = s($in, $k, 10);
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) fail($label . ' ist kein gültiges Datum.');
  return $v;
}
function pw_ok(string $pw): bool { return strlen($pw) >= 8 && strlen($pw) <= 200 && preg_match('/[A-Za-zÄÖÜäöüß]/u', $pw) && preg_match('/\d/', $pw); }
function is_https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'); }
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }
function cookie_path(): string { $p = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/'); return $p . '/'; }
function set_sess_cookie(string $val, int $expires): void {
  setcookie(COOKIE_NAME, $val, ['expires' => $expires, 'path' => cookie_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
}

/* ---------- Anmeldung & Rechte ---------- */
function row_user(array $r): array { $r['perms'] = json_decode($r['perms'], true) ?: []; $r['active'] = (int)$r['active']; return $r; }
function current_user(): ?array {
  static $u = false;
  if ($u !== false) return $u;
  $u = null;
  $tok = (string)($_COOKIE[COOKIE_NAME] ?? '');
  if (!preg_match('/^[a-f0-9]{64}$/', $tok)) return null;
  $h = hash('sha256', $tok);
  $s = q1('SELECT * FROM sessions WHERE token_hash = ?', [$h]);
  if (!$s) return null;
  if ((int)$s['expires'] < time()) { q('DELETE FROM sessions WHERE token_hash = ?', [$h]); return null; }
  $r = q1('SELECT * FROM users WHERE id = ? AND active = 1', [$s['user_id']]);
  if (!$r) return null;
  if (!(int)$s['remember'] && (int)$s['expires'] - time() < SESSION_HOURS * 3600 - 300) {
    q('UPDATE sessions SET expires = ? WHERE token_hash = ?', [time() + SESSION_HOURS * 3600, $h]);
  }
  $u = row_user($r);
  return $u;
}
function start_session(string $userId, bool $remember): void {
  $tok = bin2hex(random_bytes(32));
  $exp = time() + ($remember ? REMEMBER_DAYS * 86400 : SESSION_HOURS * 3600);
  q('INSERT INTO sessions (token_hash, user_id, expires, remember, created) VALUES (?,?,?,?,?)', [hash('sha256', $tok), $userId, $exp, $remember ? 1 : 0, time()]);
  set_sess_cookie($tok, $remember ? $exp : 0);
  q('UPDATE users SET last_login = ? WHERE id = ?', [now_iso(), $userId]);
  if (random_int(1, 20) === 1) { q('DELETE FROM sessions WHERE expires < ?', [time()]); q('DELETE FROM login_attempts WHERE at < ?', [time() - 86400]); }
}
function need_login(): array { $u = current_user(); if (!$u) fail('Bitte melde dich an.', 401); return $u; }
/* ===== Modus „Persönliche Übersicht“: ein Kurs, keine Lehrkräfte, Azubis verwalten ihre Daten selbst ===== */
/* ===== Datenschutz ===== */
const PRIVACY_DEFAULT = 'Datenschutzerklärung für Lumen (OTA-Portal)

Stand: {{datum}}

1. Worum geht es?
Lumen ist eine persönliche Lern- und Organisationsübersicht für Auszubildende des Kurses {{kurs}} an der {{schule}}. Du kannst hier deinen Stundenplan einsehen, deine Noten, Fehlzeiten, Praxiseinsätze, Praxisbegleitungen und deinen Azubi-Ordner verwalten sowie mit deinem Kurs Dateien und Nachrichten austauschen. Diese Erklärung informiert dich nach Art. 13 und 14 der Datenschutz-Grundverordnung (DSGVO) darüber, welche personenbezogenen Daten dabei verarbeitet werden, wozu, auf welcher Rechtsgrundlage, wie lange und welche Rechte du hast.

2. Verantwortlicher
Verantwortlich für die Datenverarbeitung in diesem Portal ist:
{{betreiber}}
Kontakt: {{kontakt}}
{{hinweis}}
Ein Datenschutzbeauftragter ist für dieses Portal nicht bestellt. Bei Fragen zum Datenschutz wende dich bitte an die oben genannte Kontaktadresse.

3. Welche Daten verarbeitet werden
a) Kontodaten: Vor- und Nachname, Benutzername, Passwort (nur als nicht umkehrbarer Hash gespeichert), optional E-Mail-Adresse und Profilbild, Rolle im Portal, Kurszugehörigkeit.
b) Ausbildungsdaten, die du selbst einträgst oder aus easySoft übernimmst: Noten und Leistungsnachweise (inkl. Kompetenzschwerpunkt, Datum, Gewichtung, Bemerkung), Praxisnoten, Fehlzeiten, Praxiseinsätze, Urlaubs- und Schulblöcke, Praxisbegleitungen, Inhalte deines Azubi-Ordners (z. B. Nachweise, Stunden, Unterschriften, hochgeladene Dokumente).
c) Angaben zu deinem Anstellungs-Krankenhaus und zu Einsatzorten: Name, Adresse, Telefon, E-Mail, Fachgebiete (Unternehmensdaten, die für alle Azubis des Kurses sichtbar sind).
d) Gesundheitsdaten: Fehlzeiten können den Grund „krank“ bzw. „krank mit AU“ enthalten. Das sind besondere Kategorien personenbezogener Daten nach Art. 9 DSGVO.
e) Kommunikationsdaten: Beiträge, Dateien und Nachrichten im Kurs sowie persönliche Nachrichten.
f) OP-Standards: Beiträge, Texte und Fotos, die du freiwillig zu einem Krankenhaus einstellst (z. B. gerichtete Tische), mit deinem Namen und Datum. Fotos dürfen keine Patient*innen oder Patientendaten zeigen.
g) Klassenkasse: deine Einzahlungen (Betrag, Datum) und dein Soll-Beitrag. Diese sieht nur die Kassenverwaltung und du selbst; alle sehen nur Summen sowie sonstige Einnahmen und Ausgaben der Klasse.
h) Krankenhausdaten: Name, Adresse, Fachgebiete sowie die dienstlichen Kontaktdaten der OP-Leitung (Name, Telefon, E-Mail), die du bei der Erstanmeldung angibst. Sie sind für alle Nutzer*innen des Portals sichtbar und dienen der Einsatz- und Praxisplanung.
f) Zugangsdaten zu easySoft (nur wenn du die Verbindung selbst einrichtest): Benutzername und Passwort deines easySoft-Kontos. Das Passwort wird verschlüsselt (AES-256-GCM) gespeichert und nie angezeigt.
g) Technische Daten: IP-Adresse und Zeitpunkt bei Anmeldeversuchen (Schutz vor Missbrauch), Sitzungsdaten, Protokolle des Webservers beim Hoster.
h) Kontoanträge: Wenn du über die Anmeldeseite ein Konto beantragst, werden Name, gewünschter Benutzername, Passwort-Hash, optional E-Mail sowie deine Angaben zum Krankenhaus bis zur Entscheidung gespeichert.

4. Zwecke und Rechtsgrundlagen
- Bereitstellung des Portals und deines Kontos, Organisation deiner Ausbildung: Art. 6 Abs. 1 lit. a DSGVO (deine Einwilligung) und Art. 6 Abs. 1 lit. b DSGVO (Nutzungsverhältnis).
- Verarbeitung von Gesundheitsdaten (Krankheit als Fehlzeitgrund): Art. 9 Abs. 2 lit. a DSGVO (ausdrückliche Einwilligung). Du kannst Fehlzeiten auch ohne Angabe des Grundes eintragen.
- Automatischer Abgleich mit easySoft: Art. 6 Abs. 1 lit. a DSGVO – nur wenn du die Verbindung selbst einrichtest.
- Sicherheit des Portals (Sperre nach Fehlversuchen, Sitzungsverwaltung, Server-Protokolle): Art. 6 Abs. 1 lit. f DSGVO (berechtigtes Interesse an einem sicheren Betrieb).
Die Nutzung des Portals ist freiwillig. Wenn du nicht einwilligst, kannst du das Portal nicht nutzen; Nachteile in deiner Ausbildung entstehen dir dadurch nicht.

5. Wer deine Daten sehen kann
- Du selbst siehst alle deine Daten.
- Die Verwaltung (Administrator*in) des Portals kann Konten verwalten und hat technisch Zugriff auf die gespeicherten Daten. Sie nutzt diesen Zugriff nur, soweit es für den Betrieb, die Fehlerbehebung oder auf deinen Wunsch nötig ist.
- Andere Azubis deines Kurses sehen nur, was du im Kurs teilst (Beiträge, Dateien, Chat), deinen Namen und Profilbild sowie den gemeinsamen Stundenplan. Deine Noten, Fehlzeiten, Einsätze und dein Azubi-Ordner sind für andere Azubis nicht sichtbar. Beiträge unter „OP-Standards“ (mit deinem Namen) sind für alle Nutzer*innen des Portals sichtbar; du kannst sie jederzeit selbst ändern oder löschen.
- Hoster: {{hoster}} betreibt den Server als Auftragsverarbeiter (Art. 28 DSGVO).
- easySoft: Wenn du die Verbindung einrichtest, meldet sich das Portal mit deinen Zugangsdaten bei easySoft ({{easysoft}}) an und liest ausschließlich die Daten, die dein Konto dort selbst sehen darf. Es werden keine Daten an easySoft übertragen oder dort verändert.
- Microsoft 365: Nur wenn du dein Microsoft-Konto ausdrücklich verbindest, werden Termine mit deinem Kalender abgeglichen; dafür gelten zusätzlich die Datenschutzbestimmungen von Microsoft.
Eine Weitergabe an sonstige Dritte, ein Verkauf deiner Daten, Werbung oder Profiling finden nicht statt. Eine automatisierte Entscheidungsfindung im Sinne von Art. 22 DSGVO findet nicht statt.

6. Übermittlung in Drittländer
Die Daten werden auf dem Server des Hosters gespeichert. Eine Übermittlung in Länder außerhalb der EU/des EWR findet nicht statt, außer du verbindest selbst Microsoft 365 (siehe dort).

7. Cookies und lokale Speicherung
Das Portal verwendet ausschließlich technisch notwendige Cookies: ein Sitzungs-Cookie für die Anmeldung (bei „Angemeldet bleiben“ bis zu {{merken}} Tage gültig). Einstellungen wie Hell-/Dunkelmodus werden im Speicher deines Browsers (localStorage) abgelegt. Es gibt keine Tracking-, Analyse- oder Werbe-Cookies und keine eingebundenen Inhalte von Drittanbietern.

8. Speicherdauer
- Deine Daten werden gespeichert, solange dein Konto besteht.
- Löschst du einzelne Einträge, werden sie sofort entfernt.
- Nach Ende deiner Ausbildung bzw. wenn du die Löschung verlangst, wird dein Konto mit allen zugehörigen Daten spätestens nach 3 Monaten gelöscht.
- Trennst du die easySoft-Verbindung, werden die gespeicherten easySoft-Zugangsdaten sofort gelöscht.
- Abgelehnte Kontoanträge werden sofort gelöscht, angenommene in dein Konto überführt.
- Protokolle von Anmeldeversuchen werden nach kurzer Zeit automatisch entfernt.

9. Datensicherheit
Die Übertragung erfolgt verschlüsselt (HTTPS). Passwörter werden nur als sicherer Hash gespeichert, easySoft- und Microsoft-Zugangsdaten verschlüsselt. Nach mehreren Fehlversuchen wird die Anmeldung vorübergehend gesperrt. Der Zugriff ist über Rollen und Berechtigungen beschränkt.

10. Deine Rechte
Du hast das Recht auf Auskunft (Art. 15 DSGVO), Berichtigung (Art. 16), Löschung (Art. 17), Einschränkung der Verarbeitung (Art. 18), Datenübertragbarkeit (Art. 20) und Widerspruch gegen Verarbeitungen auf Grundlage berechtigter Interessen (Art. 21). Viele Daten kannst du direkt im Portal selbst ändern, exportieren oder löschen. Für alles andere genügt eine Nachricht an die Kontaktadresse oben.

11. Widerruf der Einwilligung
Du kannst deine Einwilligung jederzeit mit Wirkung für die Zukunft widerrufen (Art. 7 Abs. 3 DSGVO), z. B. per Nachricht an die Kontaktadresse. Dein Konto wird dann gelöscht. Die Rechtmäßigkeit der bis dahin erfolgten Verarbeitung bleibt unberührt.

12. Beschwerderecht
Du kannst dich bei einer Datenschutz-Aufsichtsbehörde beschweren, insbesondere in Hessen beim Hessischen Beauftragten für Datenschutz und Informationsfreiheit, Postfach 3163, 65021 Wiesbaden, www.datenschutz.hessen.de.

13. Änderungen
Wird diese Datenschutzerklärung wesentlich geändert, wirst du bei der nächsten Anmeldung erneut um Zustimmung gebeten.
';
function privacy_cfg(): array { $c = get_setting('privacy', []); if (!is_array($c)) $c = []; $adm = q1("SELECT name, email FROM users WHERE role = 'admin' ORDER BY created LIMIT 1");
  return ['v' => max(1, (int)($c['v'] ?? 1)), 'text' => (string)($c['text'] ?? ''), 'operator' => (string)($c['operator'] ?? ($adm['name'] ?? '')), 'contact' => (string)($c['contact'] ?? ($adm['email'] ?? '')),
    'host' => (string)($c['host'] ?? ''), 'note' => (string)($c['note'] ?? ''), 'date' => (string)($c['date'] ?? date('Y-m-d'))]; }
function privacy_text(): string { $c = privacy_cfg(); $es = es_cfg(); $course = q1('SELECT name FROM teams WHERE parent_id IS NULL ORDER BY (name = ?) DESC, created LIMIT 1', ['OTA 25/28']);
  return fill_tpl($c['text'] !== '' ? $c['text'] : PRIVACY_DEFAULT, ['datum' => date('d.m.Y', strtotime($c['date'])), 'kurs' => $course['name'] ?? 'OTA 25/28', 'schule' => brand()['name'],
    'betreiber' => $c['operator'] ?: '(bitte in den Einstellungen eintragen)', 'kontakt' => $c['contact'] ?: '(bitte in den Einstellungen eintragen)', 'hinweis' => $c['note'],
    'hoster' => $c['host'] ?: 'Der Webhoster des Portals', 'easysoft' => parse_url($es['base'], PHP_URL_HOST) ?: 'easySoft', 'merken' => (string)REMEMBER_DAYS]); }
function pm(): bool { static $v = null; if ($v === null) $v = get_setting('portal_mode', defined('PORTAL_MODE_DEFAULT') ? PORTAL_MODE_DEFAULT : 'personal') === 'personal'; return $v; }
function pm_own(array $u, string $sid): bool { return pm() && $u['role'] === 'schueler' && $sid !== '' && $sid === $u['id']; }
function need_own(string $perm, string $sid): array { $u = need_login(); if (can($u, $perm) || pm_own($u, $sid)) return $u; fail('Dafür fehlt dir die Berechtigung.', 403); }
function pm_course(): string {
  $t = q1('SELECT id FROM teams WHERE parent_id IS NULL ORDER BY (name = ?) DESC, created LIMIT 1', ['OTA 25/28']); if ($t) return $t['id'];
  $id = nid(); $own = q1("SELECT id FROM users WHERE role = 'admin' ORDER BY created LIMIT 1");
  q("INSERT INTO teams (id, name, description, owner, created) VALUES (?, 'OTA 25/28', 'Ausbildungskurs', ?, ?)", [$id, $own['id'] ?? null, now_iso()]);
  $tp = team_programs(); $tp[$id] = 'ota'; set_setting('team_programs', (object)$tp); return $id;
}
function pm_ensure(): void { if (!pm() || !q1("SELECT 1 FROM users WHERE role = 'admin'")) return; $c = pm_course(); $tm = get_setting('team_meta', []); if (!is_array($tm)) $tm = []; if (empty($tm[$c]['start'])) { $tm[$c] = array_merge(is_array($tm[$c] ?? null) ? $tm[$c] : [], ['start' => '2025-10-01']); set_setting('team_meta', (object)$tm); } q("INSERT OR IGNORE INTO team_members (team_id, user_id) SELECT ?, id FROM users WHERE role IN ('schueler', 'admin')", [$c]); }
/* lokal bearbeitete/gelöschte easySoft-Einträge nicht wieder überschreiben */
function es_detach(string $table, string $id): void { $r = q1("SELECT ext_id FROM $table WHERE id = ?", [$id]); if ($r && str_starts_with((string)$r['ext_id'], 'esp:')) { q("UPDATE $table SET ext_id = ? WHERE id = ?", ['esp!' . substr($r['ext_id'], 4), $id]); return; } if ($r && str_starts_with((string)$r['ext_id'], 'es:')) q("UPDATE $table SET ext_id = ? WHERE id = ?", ['es!' . substr($r['ext_id'], 2), $id]); }
function es_tomb_add(string $sid, ?string $ext): void { if (!$ext || !preg_match('/^esp?[:!]/', $ext)) return; $t = get_setting('es_tomb', []); if (!is_array($t)) $t = []; $l = $t[$sid] ?? []; $l[] = str_starts_with($ext, 'esp') ? 'esp:' . substr($ext, 4) : 'es:' . substr($ext, 3); $t[$sid] = array_slice(array_values(array_unique($l)), -3000); set_setting('es_tomb', $t); }
function es_tomb(string $sid): array { $t = get_setting('es_tomb', []); return is_array($t) && is_array($t[$sid] ?? null) ? $t[$sid] : []; }
function can(array $u, string $p): bool {
  if ($u['role'] === 'admin') return true;
  if ($u['role'] === 'developer') return !in_array($p, ['grades_edit', 'absences_edit', 'reports_edit', 'files_manage'], true); // Entwicklung: keine Noten/Fehlzeiten/Akten
  if (!array_key_exists($p, $u['perms'])) return !empty(ROLE_DEFAULTS[$u['role']][$p]); // neue Rechte: Standard der Rolle
  return !empty($u['perms'][$p]);
}
function need(string $p): array { $u = need_login(); if (!can($u, $p)) fail('Dafür fehlt dir die Berechtigung.', 403); return $u; }
function is_member(string $teamId, string $userId): bool { return (bool)q1('SELECT 1 FROM team_members WHERE team_id = ? AND user_id = ?', [$teamId, $userId]); }
function team_or_fail(string $id): array { $t = q1('SELECT * FROM teams WHERE id = ?', [$id]); if (!$t) fail('Team nicht gefunden.', 404); return $t; }
function need_team_access(array $u, string $teamId): array { $t = team_or_fail($teamId); if (!is_super($u) && !is_member($teamId, $u['id'])) fail('Du bist kein Mitglied dieses Teams.', 403); return $t; }
function can_manage_team(array $u, array $t): bool {
  if (is_super($u)) return true;
  if (is_space($t) && $t['owner'] === $u['id']) return true;   // v54: Ersteller*in eines Spaces verwaltet ihn
  if (can($u, 'teams_create') && ($t['owner'] === $u['id'] || is_member($t['id'], $u['id']))) return true;
  if (!empty($t['parent_id'])) { $p = q1('SELECT * FROM teams WHERE id = ?', [$t['parent_id']]); if ($p && can($u, 'teams_create') && ($p['owner'] === $u['id'] || is_member($p['id'], $u['id']))) return true; }
  return false;
}
function student_or_fail(string $id): array { $s = q1("SELECT * FROM users WHERE id = ? AND role = 'schueler'", [$id]); if (!$s) fail('Bitte eine*n gültige*n Schüler*in wählen.'); return $s; }
function active_admins(string $exceptId = ''): int { return (int)q1("SELECT COUNT(*) c FROM users WHERE role = 'admin' AND active = 1 AND id <> ?", [$exceptId])['c']; }

/* ---------- Daten für den angemeldeten Benutzer ---------- */
function pub_user(array $r, array $me): array {
  $o = ['id' => $r['id'], 'username' => $r['username'], 'name' => $r['name'], 'role' => $r['role'], 'active' => (bool)(int)$r['active'], 'prefs' => json_decode((string)($r['prefs'] ?? '{}'), true) ?: (object)[], 'avatar' => $r['avatar'] ?? null, 'funcs' => array_values(array_intersect(json_decode((string)($r['funcs'] ?? '[]'), true) ?: [], USER_FUNCS))];
  if ($me['role'] !== 'schueler' || $r['id'] === $me['id']) $o['email'] = $r['email'] ?? '';
  if ($r['id'] === $me['id']) { $o['privacyV'] = (int)($r['privacy_v'] ?? 0); $o['profile'] = profile_of($r); }
  if (photo_hidden($r, $me)) $o['avatar'] = null;
  if ($r['id'] === $me['id'] || can($me, 'users_manage')) {
    $o['perms'] = is_array($r['perms']) ? $r['perms'] : (json_decode((string)$r['perms'], true) ?: []);
    $o['lastLogin'] = $r['last_login'];
  }
  return $o;
}
function snapshot(array $me): array {
  pm_ensure(); if (q1("SELECT 1 FROM users WHERE role = 'admin'")) { inst_seed(); wiki_seed(); }
  $student = $me['role'] === 'schueler';
  $admin = is_super($me);
  $hide = is_dev($me);
  $myTeams = qcol('SELECT team_id FROM team_members WHERE user_id = ?', [$me['id']]);
  $teamRows = ($student) ? qa('SELECT * FROM teams WHERE id IN (' . inq($myTeams) . ')', $myTeams) : (pm() ? qa('SELECT * FROM teams WHERE parent_id IS NULL OR parent_id = \'\' OR id IN (' . inq($myTeams) . ')', $myTeams) : qa('SELECT * FROM teams'));   // v54: private Spaces der Azubis sieht der Admin nur als Mitglied
  $teamIds = array_column($teamRows, 'id');
  $members = [];
  foreach (qa('SELECT team_id, user_id FROM team_members WHERE team_id IN (' . inq($teamIds) . ')', $teamIds) as $m) $members[$m['team_id']][] = $m['user_id'];
  $teams = array_map(function ($t) use ($members) {
    return ['id' => $t['id'], 'avatar' => $t['avatar'] ?? null, 'parentId' => $t['parent_id'] ?: '', 'name' => $t['name'], 'description' => $t['description'], 'owner' => $t['owner'], 'created' => $t['created'], 'members' => $members[$t['id']] ?? []];
  }, $teamRows);
  $contentTeams = $admin ? $teamIds : $myTeams;   // Infos, Chat, Dateien nur für Mitglieder
  $ct = inq($contentTeams);

  $tt = $student ? qa("SELECT * FROM timetable WHERE team_id IN ($ct)", $contentTeams) : qa('SELECT * FROM timetable');
  $grades = $hide ? [] : ($student ? qa('SELECT * FROM grades WHERE student_id = ?', [$me['id']]) : qa('SELECT * FROM grades'));
  $abs = $hide ? [] : ($student ? qa('SELECT * FROM absences WHERE student_id = ?', [$me['id']]) : qa('SELECT * FROM absences'));

  $g = []; $p = [];
  foreach ($grades as $r) {
    $o = ['id' => $r['id'], 'studentId' => $r['student_id'], 'type' => $r['type'], 'value' => (float)$r['value'], 'weight' => (float)$r['weight'],
          'date' => $r['date'], 'comment' => $r['comment'], 'by' => $r['by_id'], 'updated' => $r['updated'], 'ks' => (int)($r['ks'] ?? 0), 'src' => str_starts_with((string)($r['ext_id'] ?? ''), 'es:') ? 'easysoft' : ''];
    if ($r['kind'] === 'praxis') { $o['area'] = $r['gkey']; $o['assessor'] = $r['assessor']; $p[] = $o; } else { $o['subject'] = $r['gkey']; $g[] = $o; }
  }
  $seen = [];
  foreach (qa('SELECT team_id, at FROM seen WHERE user_id = ?', [$me['id']]) as $r) $seen[$me['id'] . ':' . $r['team_id']] = $r['at'];

  return [
    'me' => pub_user($me, $me),
    'users' => array_map(function ($r) use ($me) { return pub_user($r, $me); }, qa('SELECT * FROM users ORDER BY name')),
    'teams' => $teams,
    'timetable' => array_map(function ($r) { return ['id' => $r['id'], 'teamId' => $r['team_id'], 'day' => (int)$r['day'], 'slot' => (int)$r['slot'], 'subject' => $r['subject'], 'teacherId' => $r['teacher_id'], 'room' => $r['room'], 'note' => $r['note'], 'week' => $r['week'], 'status' => $r['status'], 'color' => $r['color'], 'unitId' => $r['unit_id'] ?? null, 'extTeacher' => $r['ext_teacher'] ?? '', 'src' => str_starts_with((string)($r['ext_id'] ?? ''), 'es:') ? 'easysoft' : '']; }, $tt),
    'grades' => $g,
    'practical' => $p,
    'absences' => array_map(function ($r) { return ['id' => $r['id'], 'studentId' => $r['student_id'], 'from' => $r['from_d'], 'to' => $r['to_d'], 'type' => $r['type'], 'area' => $r['area'], 'note' => $r['note'], 'hours' => (float)($r['hours'] ?? 0), 'by' => $r['by_id'], 'updated' => $r['updated'],
      'status' => $r['status'], 'reportedAt' => $r['reported_at'], 'decidedBy' => $r['decided_by'], 'decidedAt' => $r['decided_at'], 'decisionNote' => $r['decision_note'], 'src' => str_starts_with((string)($r['ext_id'] ?? ''), 'es:') ? 'easysoft' : '']; }, $abs),
    'posts' => posts_for($me, $contentTeams, $student),
    'events' => array_map(function ($r) { return ['id' => $r['id'], 'teamId' => $r['team_id'] ?: '', 'scope' => $r['scope'], 'title' => $r['title'], 'type' => $r['type'], 'date' => $r['date'], 'dateTo' => $r['date_to'] ?: '', 'start' => $r['start'], 'end' => $r['end_t'], 'location' => $r['location'], 'note' => $r['note'], 'createdBy' => $r['created_by'], 'busy' => (int)($r['busy'] ?? 0), 'source' => $r['source'] ?? '', 'onlineUrl' => $r['online_url'] ?? '']; }, qa("SELECT * FROM events WHERE (scope = 'team' AND team_id IN ($ct)) OR scope = 'all' OR (scope = 'private' AND created_by = ?) ORDER BY date", array_merge($contentTeams, [$me['id']]))),
    'visits' => array_map(function ($r) { return ['id' => $r['id'], 'studentId' => $r['student_id'], 'date' => $r['date'], 'time' => $r['time'], 'location' => $r['location'], 'area' => $r['area'], 'teacherId' => $r['teacher_id'], 'companion' => $r['companion'] ?? '', 'note' => $r['note'], 'status' => $r['status'], 'createdBy' => $r['created_by']]; },
      $student ? qa('SELECT * FROM visits WHERE student_id = ? ORDER BY date', [$me['id']]) : qa('SELECT * FROM visits ORDER BY date')),
    'chatSeen' => (object)array_reduce(qa("SELECT * FROM chat_seen WHERE team_id IN ($ct)", $contentTeams), function ($acc, $r) { $acc[$r['team_id']][$r['user_id']] = $r['at']; return $acc; }, []),
    'assignments' => array_map(function ($r) { return ['id' => $r['id'], 'teamId' => $r['team_id'], 'title' => $r['title'], 'body' => $r['body'], 'due' => $r['due'], 'createdBy' => $r['created_by'], 'created' => $r['created']]; }, qa("SELECT * FROM assignments WHERE team_id IN ($ct)", $contentTeams)),
    'submissions' => array_map(function ($r) { return ['id' => $r['id'], 'assignmentId' => $r['assignment_id'], 'studentId' => $r['student_id'], 'text' => $r['text'], 'fileName' => $r['file_name'], 'fileSize' => $r['file_size'] === null ? null : (int)$r['file_size'], 'submittedAt' => $r['submitted_at'], 'feedback' => $r['feedback'], 'feedbackBy' => $r['feedback_by'], 'feedbackAt' => $r['feedback_at']]; },
      $student ? qa("SELECT s.* FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE s.student_id = ? AND a.team_id IN ($ct)", array_merge([$me['id']], $contentTeams))
               : qa("SELECT s.* FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE a.team_id IN ($ct)", $contentTeams)),
    'hidden' => $hide,
    'practiceHours' => $student ? array_map('ph_row', qa('SELECT * FROM practice_hours WHERE student_id = ? ORDER BY date', [$me['id']])) : [],
    'practicePa' => $student ? array_map('pa_row', qa('SELECT * FROM practice_pa WHERE student_id = ? ORDER BY date', [$me['id']])) : [],
    'practiceSummary' => ($student || $hide) ? [] : qa('SELECT student_id AS studentId, area, SUM(hours) AS hours, SUM(CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END) AS open FROM practice_hours GROUP BY student_id, area'),
    'nightSummary' => ($student || $hide) ? [] : qa("SELECT student_id AS studentId, SUM(hours) AS hours FROM practice_hours WHERE shift = 'nacht' AND area <> 'nacht' GROUP BY student_id"),
    'folderMeta' => $hide ? (object)[] : (function () use ($student, $me) { $o = []; foreach ($student ? [q1('SELECT id, folder_meta FROM users WHERE id = ?', [$me['id']])] : qa("SELECT id, folder_meta FROM users WHERE role = 'schueler' OR id = ?", [$me['id']]) as $r) $o[$r['id']] = folder_meta($r) ?: (object)[]; return $o ?: (object)[]; })(),
    'records' => records_for($me),
    'busy' => $student ? [] : array_map(function ($r) use ($me) { $mine = $r['created_by'] === $me['id'] || $r['scope'] !== 'private';
      return ['id' => $r['id'], 'teacherId' => $r['created_by'], 'date' => $r['date'], 'dateTo' => $r['date_to'] ?: '', 'start' => $r['start'], 'end' => $r['end_t'], 'title' => $mine ? $r['title'] : 'Termin']; },
      qa("SELECT e.* FROM events e JOIN users u ON u.id = e.created_by WHERE e.busy = 1 AND u.role <> 'schueler' AND COALESCE(e.date_to, e.date) >= ?", [date('Y-m-d', strtotime('-60 days'))])),
    'rfiles' => array_map(function ($r) { return ['id' => $r['id'], 'ownerKind' => $r['owner_kind'], 'ownerId' => $r['owner_id'], 'name' => $r['name'], 'category' => $r['category'], 'size' => (int)$r['size'], 'mime' => $r['mime'], 'by' => $r['by_id'], 'date' => $r['date']]; },
      array_merge(qa("SELECT * FROM rfiles WHERE owner_kind IN ('print', 'opstd', 'instrument', 'book', 'bookcover') ORDER BY date DESC"), $student ? qa("SELECT * FROM rfiles WHERE owner_kind = 'student' AND owner_id = ? ORDER BY date DESC", [$me['id']]) : array_merge(can($me, 'files_manage') ? qa("SELECT * FROM rfiles WHERE owner_kind = 'student' ORDER BY date DESC") : [], can($me, 'applicants_manage') ? qa("SELECT * FROM rfiles WHERE owner_kind = 'applicant' ORDER BY date DESC") : []))),
    'mailReady' => defined('MAIL_FROM') && MAIL_FROM !== '' && function_exists('mail'),
    'signatures' => $student ? array_map('sig_row', qa('SELECT * FROM signatures WHERE student_id = ? ORDER BY created DESC LIMIT 200', [$me['id']])) : [],
    'paSummary' => ($student || $hide) ? [] : qa('SELECT student_id AS studentId, area, SUM(hours) AS hours, SUM(CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END) AS open FROM practice_pa GROUP BY student_id, area'),
    'pdocs' => $hide ? [] : array_map(function ($r) { return ['id' => $r['id'], 'studentId' => $r['student_id'], 'kind' => $r['kind'], 'title' => $r['title'], 'meta' => json_decode($r['meta'], true) ?: (object)[], 'status' => $r['status'], 'updated' => $r['updated'], 'created' => $r['created'], 'verifiedBy' => $r['verified_by'], 'verifiedAt' => $r['verified_at']]; },
      $student ? qa('SELECT id, student_id, kind, title, meta, status, updated, created, verified_by, verified_at FROM pdocs WHERE student_id = ? ORDER BY created', [$me['id']]) : qa('SELECT id, student_id, kind, title, meta, status, updated, created, verified_by, verified_at FROM pdocs ORDER BY created')),
    'teamMsgs' => array_map(function ($r) { return ['id' => $r['id'], 'teamId' => $r['team_id'], 'authorId' => $r['author_id'], 'text' => $r['text'], 'date' => $r['date']]; }, qa("SELECT * FROM team_msgs WHERE team_id IN ($ct)", $contentTeams)),
    'files' => array_map(function ($r) { return ['id' => $r['id'], 'teamId' => $r['team_id'], 'folderId' => $r['folder_id'] ?: '', 'uploaderId' => $r['uploader_id'], 'name' => $r['name'], 'size' => (int)$r['size'], 'type' => $r['mime'], 'date' => $r['date']]; }, qa("SELECT * FROM files WHERE team_id IN ($ct)", $contentTeams)),
    'folders' => array_map(function ($r) { return ['id' => $r['id'], 'teamId' => $r['team_id'], 'parentId' => $r['parent_id'] ?: '', 'name' => $r['name'], 'createdBy' => $r['created_by'], 'created' => $r['created']]; }, qa("SELECT * FROM folders WHERE team_id IN ($ct)", $contentTeams)),
    'settings' => ['slots' => slots(), 'absenceRules' => abs_rules(), 'grading' => get_setting('grading', null), 'practiceAreas' => program('ota')['areas'], 'paPct' => (float)get_setting('pa_pct', 10), 'programs' => programs(), 'teamPrograms' => (object)team_programs(), 'defaultProgram' => default_program(), 'brand' => brand(), 'gradeTypes' => (object)(get_setting('grade_types', []) ?: []), 'teamMeta' => (object)(get_setting('team_meta', []) ?: [])],
    'ms' => ms_me_info($me),
    'mode' => pm() ? 'personal' : 'school', 'course' => pm() ? pm_course() : null, 'privacyV' => privacy_cfg()['v'], 'sigOn' => sig_on(), 'peers' => (object)peers_for($me), 'social' => social_snapshot($me),
    'todos' => array_map(fn($r) => ['id' => $r['id'], 'teamId' => $r['team_id'], 'text' => $r['text'], 'due' => $r['due'] ?: '', 'assignee' => $r['assignee'] ?: '', 'done' => (bool)(int)$r['done'], 'doneBy' => $r['done_by'] ?: '', 'doneAt' => $r['done_at'] ?: '', 'by' => $r['created_by'] ?: '', 'date' => $r['created'], 'sort' => (int)$r['sort']], qa("SELECT * FROM space_todos WHERE team_id IN ($ct) ORDER BY done, sort, created", $contentTeams)),
    'notes' => (object)array_column(array_map(fn($r) => ['teamId' => $r['team_id'], 'v' => ['body' => $r['body'], 'updated' => $r['updated'] ?: '', 'by' => $r['updated_by'] ?: '']], qa("SELECT * FROM space_notes WHERE team_id IN ($ct)", $contentTeams)), 'v', 'teamId'),
    'wikiV' => wiki_version(),   // v56: Wissensdaten separat (action=wiki_list), nur bei Änderungen neu laden
'faq' => get_setting('faq', null), 'changelog' => get_setting('changelog', null), 'cash' => cash_snapshot($me),
    'privacyCfg' => is_super($me) ? (function () { $c = privacy_cfg(); $c['default'] = PRIVACY_DEFAULT; return $c; })() : null,
    'signups' => can($me, 'users_manage') ? array_map(function ($r) { return ['id' => $r['id'], 'first' => $r['first'], 'last' => $r['last'], 'username' => $r['username'], 'email' => $r['email'], 'facilityId' => $r['fac_id'], 'facility' => json_decode($r['fac_data'], true) ?: [], 'created' => $r['created']]; }, qa('SELECT * FROM signup_requests ORDER BY created')) : [],
    'es' => (function () use ($me) { $c = es_cfg(); if (!$c['enabled']) return ['enabled' => false, 'base' => is_super($me) ? $c['base'] : '', 'admin' => is_super($me) ? ['days' => $c['days'], 'past' => $c['past'], 'future' => $c['future'], 'cronKey' => $c['cronKey']] : null];
      $o = ['enabled' => true, 'base' => $c['base'], 'days' => $c['days'], 'gap' => es_gap(), 'me' => ($me['role'] === 'schueler' || is_super($me)) ? es_info($me['id']) : null];
      if (can($me, 'users_manage')) { $o['links'] = []; foreach (qa('SELECT user_id FROM es_links') as $r) $o['links'][$r['user_id']] = es_info($r['user_id']); $o['links'] = (object)$o['links']; }
      if (is_super($me)) $o['admin'] = ['days' => $c['days'], 'past' => $c['past'], 'future' => $c['future'], 'cronKey' => $c['cronKey']];
      return $o; })(),
    'dms' => array_map(function ($r) { return ['id' => $r['id'], 'from' => $r['from_id'], 'to' => $r['to_id'], 'text' => $r['text'], 'date' => $r['date'], 'read' => (bool)(int)$r['read'], 'readAt' => $r['read_at']]; }, qa('SELECT * FROM dms WHERE from_id = ? OR to_id = ?', [$me['id'], $me['id']])),
    'seen' => (object)$seen,
    'pwRequests' => can($me, 'users_manage') ? array_map(function ($r) { return ['id' => $r['id'], 'userId' => $r['user_id'], 'note' => $r['note'], 'date' => $r['date']]; }, qa('SELECT * FROM pw_requests ORDER BY date')) : [],
    'maxUpload' => upload_limit(),
    'maxUploadConfig' => MAX_UPLOAD_MB * 1048576,
  ];
}

function posts_for(array $me, array $teams, bool $student): array {
  $ct = inq($teams);
  $rows = qa("SELECT * FROM posts WHERE team_id IN ($ct)", $teams);
  $acks = []; foreach (qa("SELECT a.post_id, a.user_id FROM post_acks a JOIN posts p ON p.id = a.post_id WHERE p.team_id IN ($ct)", $teams) as $a) $acks[$a['post_id']][] = $a['user_id'];
  $votes = []; foreach (qa("SELECT v.post_id, v.user_id, v.choices FROM poll_votes v JOIN posts p ON p.id = v.post_id WHERE p.team_id IN ($ct)", $teams) as $v) $votes[$v['post_id']][$v['user_id']] = json_decode($v['choices'], true) ?: [];
  $tg = array_map(fn($r) => 'p:' . $r['id'], $rows); $re = reacts_for($tg); $cm = comments_for($tg);
  return array_map(function ($r) use ($me, $student, $acks, $votes, $re, $cm) {
    $o = ['id' => $r['id'], 'teamId' => $r['team_id'], 'authorId' => $r['author_id'], 'title' => $r['title'], 'body' => $r['body'], 'date' => $r['date'], 'pinned' => (bool)(int)$r['pinned'], 'needAck' => (bool)(int)$r['need_ack'],
      'reacts' => (object)($re['p:' . $r['id']] ?? []), 'comments' => $cm['p:' . $r['id']] ?? []];
    $a = $acks[$r['id']] ?? [];
    $o['acked'] = in_array($me['id'], $a, true);
    if (!$student) $o['acks'] = $a; // Wer gelesen hat, sehen nur Lehrkräfte
    if ($r['poll']) {
      $poll = json_decode($r['poll'], true) ?: ['options' => []];
      $counts = array_fill(0, count($poll['options']), 0); $vs = $votes[$r['id']] ?? [];
      foreach ($vs as $ch) foreach ($ch as $c) if (isset($counts[$c])) $counts[$c]++;
      $o['poll'] = ['options' => $poll['options'], 'multi' => !empty($poll['multi']), 'counts' => $counts, 'voters' => count($vs), 'mine' => $vs[$me['id']] ?? []];
    }
    return $o;
  }, $rows);
}

function ph_row(array $r): array { return ['id' => $r['id'], 'studentId' => $r['student_id'], 'date' => $r['date'], 'area' => $r['area'], 'hours' => (float)$r['hours'], 'signer' => $r['signer'], 'shift' => $r['shift'] ?? '', 'note' => $r['note'], 'sigId' => $r['sig_id'] ?? null, 'verifiedBy' => $r['verified_by'], 'verifiedAt' => $r['verified_at']]; }

/* ---------- Anfrage ---------- */
$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$getActions = ['status', 'state', 'file', 'backup', 'sub_file', 'img', 'hours_list', 'pdoc', 'pimg', 'sig_info', 'sig_img', 'rfile', 'logo', 'ms_start', 'ms_callback', 'ms_cron', 'es_cron', 'privacy', 'app_logo', 'signup_info', 'wiki_list'];
if (in_array($action, $getActions, true)) {
  if ($method !== 'GET') fail('Methode nicht erlaubt.', 405);
} else {
  if ($method !== 'POST') fail('Methode nicht erlaubt.', 405);
  /* Schutz gegen Cross-Site-Anfragen: eigener Header + gleiche Herkunft */
  if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'schulportal') fail('Ungültige Anfrage.', 403);
  $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
  if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) fail('Ungültige Herkunft.', 403);
}
$in = [];
if ($method === 'POST' && $action !== 'upload') {
  $raw = file_get_contents('php://input');
  $in = json_decode($raw ?: '[]', true);
  if (!is_array($in)) $in = [];
}

switch ($action) {

/* ===== Microsoft 365 ===== */
case 'ms_start': {
  $mode = ($_GET['mode'] ?? '') === 'link' ? 'link' : 'login'; $uid = null;
  if ($mode === 'login') { if (!ms_feature('login')) ms_back('ms_error=' . rawurlencode('Die Anmeldung mit Microsoft ist nicht eingerichtet.')); }
  else { $u = current_user(); if (!$u) ms_back('ms_error=' . rawurlencode('Bitte zuerst anmelden.')); if (pm() && !is_super($u)) ms_back('ms_error=' . rawurlencode('Microsoft 365 kann nur die Verwaltung verbinden.')); if (!ms_ready()) ms_back('ms_error=' . rawurlencode('Microsoft 365 ist nicht eingerichtet.')); $uid = $u['id']; }
  q('DELETE FROM ms_pending WHERE at < ?', [time() - 900]);
  $state = bin2hex(random_bytes(16)); $ver = bin2hex(random_bytes(32));
  q('INSERT INTO ms_pending (state, mode, user_id, verifier, at) VALUES (?,?,?,?,?)', [$state, $mode, $uid, $ver, time()]);
  $ch = rtrim(strtr(base64_encode(hash('sha256', $ver, true)), '+/', '-_'), '=');
  $c = ms_cfg();
  $q = ['client_id' => $c['clientId'], 'response_type' => 'code', 'redirect_uri' => ms_redirect_uri(), 'response_mode' => 'query', 'scope' => ms_scopes(), 'state' => $state,
    'code_challenge' => $ch, 'code_challenge_method' => 'S256', 'prompt' => 'select_account'];
  header('Location: ' . MS_LOGIN_BASE . '/' . rawurlencode($c['tenant']) . '/oauth2/v2.0/authorize?' . http_build_query($q)); exit;
}
case 'ms_callback': {
  $state = (string)($_GET['state'] ?? '');
  $p = preg_match('/^[a-f0-9]{32}$/', $state) ? q1('SELECT * FROM ms_pending WHERE state = ? AND at > ?', [$state, time() - 900]) : null;
  if (!$p) ms_back('ms_error=' . rawurlencode('Die Microsoft-Anmeldung ist abgelaufen. Bitte erneut versuchen.'));
  q('DELETE FROM ms_pending WHERE state = ?', [$state]);
  if (!empty($_GET['error'])) ms_back('ms_error=' . rawurlencode(($_GET['error'] ?? '') === 'access_denied' ? 'Die Anmeldung wurde abgebrochen.' : 'Microsoft: ' . mb_substr((string)($_GET['error_description'] ?? $_GET['error']), 0, 200)));
  try {
    $t = ms_token_req(['grant_type' => 'authorization_code', 'code' => (string)($_GET['code'] ?? ''), 'redirect_uri' => ms_redirect_uri(), 'code_verifier' => $p['verifier'], 'scope' => ms_scopes()]);
    [$code, $res] = http_req('GET', MS_GRAPH_BASE . '/me?$select=id,displayName,mail,userPrincipalName', ['Authorization: Bearer ' . $t['access_token'], 'Accept: application/json']);
    $me = json_decode($res, true); if ($code >= 400 || empty($me['id'])) throw new RuntimeException('Das Microsoft-Profil konnte nicht gelesen werden.');
  } catch (RuntimeException $e) { ms_back('ms_error=' . rawurlencode($e->getMessage())); }
  $oid = (string)$me['id']; $mail = mb_strtolower((string)($me['mail'] ?? '')); $upn = mb_strtolower((string)($me['userPrincipalName'] ?? '')); $show = $mail ?: $upn;
  $link = q1('SELECT * FROM ms_links WHERE oid = ?', [$oid]);
  if ($p['mode'] === 'link') {
    if ($link && $link['user_id'] !== $p['user_id']) ms_back('ms_error=' . rawurlencode('Dieses Microsoft-Konto ist bereits mit einem anderen Portal-Konto verbunden.'));
    ms_save_tokens($p['user_id'], $oid, $show, $t); ms_back('ms=linked');
  }
  $uid = $link['user_id'] ?? null;
  if (!$uid) {
    $cand = qa("SELECT id FROM users WHERE active = 1 AND email <> '' AND (lower(email) = ? OR lower(email) = ?)", [$mail ?: '#', $upn ?: '#']);
    if (count($cand) !== 1) ms_back('ms_error=' . rawurlencode('Kein Portal-Konto mit der Adresse ' . $show . ' gefunden. Bitte einmal normal anmelden und im Profil „Microsoft-Konto verbinden“ wählen – oder die Verwaltung bitten, die E-Mail-Adresse einzutragen.'));
    $uid = $cand[0]['id'];
  }
  $u = q1('SELECT * FROM users WHERE id = ?', [$uid]);
  if (!$u || !(int)$u['active']) ms_back('ms_error=' . rawurlencode('Dieses Konto ist deaktiviert. Bitte wende dich an die Verwaltung.'));
  ms_save_tokens($uid, $oid, $show, $t);
  start_session($uid, true);
  ms_back('ms=login');
}
case 'ms_unlink': {
  $u = need_login();
  q('DELETE FROM ms_links WHERE user_id = ?', [$u['id']]);
  if (!empty($in['removeEvents'])) q("DELETE FROM events WHERE created_by = ? AND source = 'ms'", [$u['id']]);
  out();
}
case 'privacy': { out(['text' => privacy_text(), 'v' => privacy_cfg()['v']]); }
case 'privacy_accept': { $u = need_login(); $v = (int)($in['v'] ?? 0); if ($v !== privacy_cfg()['v']) fail('Die Datenschutzerklärung wurde inzwischen geändert. Bitte lade die Seite neu.');
  q('UPDATE users SET privacy_at = ?, privacy_v = ? WHERE id = ?', [now_iso(), $v, $u['id']]); out(); }
case 'privacy_decline': { $u = need_login(); q('UPDATE users SET privacy_v = 0, privacy_at = NULL WHERE id = ?', [$u['id']]); out(); }
case 'changelog_save': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  if (!empty($in['reset'])) { q('DELETE FROM settings WHERE key = ?', ['changelog']); out(['changelog' => null]); }
  $list = $in['entries'] ?? null; if (!is_array($list)) fail('Ungültiger Changelog.');
  $clean = [];
  foreach (array_slice($list, 0, 200) as $e) {
    if (!is_array($e)) continue;
    $v = trim(mb_substr((string)($e['v'] ?? ''), 0, 20)); $d = (string)($e['date'] ?? ''); $t = trim(mb_substr((string)($e['title'] ?? ''), 0, 100));
    $items = [];
    foreach (array_slice(is_array($e['items'] ?? null) ? $e['items'] : [], 0, 60) as $it) { $it = trim(mb_substr(str_replace("\r", '', (string)$it), 0, 600)); if ($it !== '') $items[] = $it; }
    if ($v === '' && !$items && $t === '') continue;
    if ($v === '') fail('Jeder Eintrag braucht eine Versionsnummer.');
    if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) fail('Ungültiges Datum.');
    $clean[] = ['v' => $v, 'date' => $d, 'title' => $t, 'items' => $items];
  }
  set_setting('changelog', $clean); out(['changelog' => $clean]);
}
case 'faq_save': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  if (!empty($in['reset'])) { q('DELETE FROM settings WHERE key = ?', ['faq']); out(['faq' => null]); }
  $cats = $in['cats'] ?? null; if (!is_array($cats)) fail('Ungültige FAQ.');
  $clean = []; $n = 0;
  foreach (array_slice($cats, 0, 40) as $c) {
    if (!is_array($c)) continue;
    $name = trim(mb_substr((string)($c['cat'] ?? ''), 0, 80)); $items = [];
    foreach (array_slice(is_array($c['items'] ?? null) ? $c['items'] : [], 0, 80) as $it) {
      if (!is_array($it)) continue;
      $qq = trim(mb_substr(str_replace("\r", '', (string)($it[0] ?? '')), 0, 300)); $aa = trim(mb_substr(str_replace("\r", '', (string)($it[1] ?? '')), 0, 4000));
      if ($qq === '' && $aa === '') continue; if ($qq === '') fail('Jede Antwort braucht eine Frage.');
      $items[] = [$qq, $aa]; $n++;
    }
    if ($name === '' && !$items) continue;
    $clean[] = ['cat' => $name !== '' ? $name : 'Allgemein', 'who' => ($c['who'] ?? '') === 'admin' ? 'admin' : '', 'items' => $items];
  }
  if ($n > 600) fail('Zu viele Fragen.');
  set_setting('faq', $clean); out(['faq' => $clean]);
}
case 'privacy_save': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); $c = privacy_cfg();
  foreach (['operator' => 160, 'contact' => 200, 'host' => 200, 'note' => 500] as $k => $n) $c[$k] = s($in, $k, $n);
  $t = (string)($in['text'] ?? ''); if (strlen($t) > 60000) fail('Text zu lang.'); $c['text'] = trim($t) === trim(PRIVACY_DEFAULT) ? '' : str_replace("\r", '', $t);
  if (!empty($in['bump'])) { $c['v']++; $c['date'] = date('Y-m-d'); }
  set_setting('privacy', $c); out(['v' => $c['v']]);
}
case 'app_logo_upload': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  if (empty($_FILES['image'])) fail('Kein Bild empfangen.'); $f = $_FILES['image']; if ((int)$f['error'] !== UPLOAD_ERR_OK) fail('Das Logo konnte nicht hochgeladen werden.');
  if ((int)$f['size'] > 2 * 1048576) fail('Das Logo ist zu groß (max. 2 MB).');
  $info = @getimagesize($f['tmp_name']); if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $info[0] > 6000 || $info[1] > 6000) fail('Bitte ein Logo als PNG, JPG, WebP oder GIF hochladen.');
  $stored = 'applogo_' . bin2hex(random_bytes(10)); if (!move_uploaded_file($f['tmp_name'], DATA_DIR . '/files/' . $stored)) fail('Das Logo konnte nicht gespeichert werden.', 500);
  $b = brand_raw(); if (!empty($b['appLogo']) && is_string($b['appLogo'])) @unlink(DATA_DIR . '/files/' . basename($b['appLogo']));
  $b['appLogo'] = $stored; $b['appLogoV'] = time(); set_setting('brand', $b); out(['brand' => brand()]);
}
case 'app_logo_remove': { $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); $b = brand_raw(); if (!empty($b['appLogo']) && is_string($b['appLogo'])) @unlink(DATA_DIR . '/files/' . basename($b['appLogo'])); unset($b['appLogo']); set_setting('brand', $b); out(['brand' => brand()]); }
case 'app_name_save': { $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); $b = brand_raw(); $b['appName'] = s($in, 'appName', 80); set_setting('brand', $b); out(['brand' => brand()]); }
case 'app_logo': {
  $b = brand_raw(); if (empty($b['appLogo']) || !is_string($b['appLogo'])) fail('Kein Logo.', 404);
  $path = DATA_DIR . '/files/' . basename($b['appLogo']); $info = @getimagesize($path); if (!$info) fail('Kein Logo.', 404);
  header('Content-Type: ' . image_type_to_mime_type($info[2])); header('Cache-Control: public, max-age=31536000, immutable'); header('X-Content-Type-Options: nosniff'); header('Content-Length: ' . filesize($path));
  while (ob_get_level()) ob_end_clean(); readfile($path); exit;
}
/* ===== Kontoantrag von der Anmeldeseite (Prüfung durch die Verwaltung) ===== */
case 'signup_info': {
  if (!pm() || !q1("SELECT 1 FROM users WHERE role = 'admin'")) fail('Kontoanträge sind nicht möglich.', 403);
  $p = program('ota'); $areas = [];
  foreach ($p['areas'] as $a) { if (($a['k'] ?? '') === 'nacht') continue; if (!empty($a['wp']) && !empty($a['choices'])) { foreach ($a['choices'] as $c) $areas['wp:' . $c] = $c . ' (Wahlpflicht)'; } else $areas[$a['k']] = $a['n']; }
  out(['facilities' => array_map(function ($r) { $d = json_decode($r['data'], true) ?: []; return ['id' => $r['id'], 'name' => $d['name'] ?? '', 'address' => $d['address'] ?? '', 'phone' => $d['phone'] ?? '', 'email' => $d['email'] ?? '', 'opKnown' => trim((string)($d['opPhone'] ?? '')) !== '' && trim((string)($d['opEmail'] ?? '')) !== '', 'areas' => $d['areas'] ?? []]; },
    qa("SELECT id, data FROM records WHERE kind = 'facility' ORDER BY json_extract(data, '$.name')")), 'areas' => $areas]);
}
case 'signup_request': {
  if (!pm() || !q1("SELECT 1 FROM users WHERE role = 'admin'")) fail('Kontoanträge sind nicht möglich.', 403);
  if (s($in, 'website', 50) !== '') out(); /* Honeypot */
  if ((int)q1('SELECT COUNT(*) c FROM signup_requests WHERE ip = ? AND created > ?', [client_ip(), gmdate('c', time() - 3600)])['c'] >= 3) fail('Zu viele Anträge. Bitte später erneut versuchen.', 429);
  if ((int)q1('SELECT COUNT(*) c FROM signup_requests')['c'] >= 60) fail('Zurzeit können keine weiteren Anträge angenommen werden.', 429);
  $first = s($in, 'first', 60, 'Vorname'); $last = s($in, 'last', 60, 'Nachname');
  $username = strtolower(s($in, 'username', 40, 'Benutzername'));
  if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) fail('Benutzername: mind. 3 Zeichen, nur a–z, 0–9, Punkt, Binde- und Unterstrich.');
  if (q1('SELECT 1 FROM users WHERE username = ?', [$username]) || q1('SELECT 1 FROM signup_requests WHERE username = ?', [$username])) fail('Dieser Benutzername ist schon vergeben. Bitte einen anderen wählen.');
  $pw = (string)($in['password'] ?? ''); if (!pw_ok($pw)) fail('Das Passwort muss mind. 8 Zeichen sowie Buchstaben und Ziffern enthalten.');
  $email = s($in, 'email', 120); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige E-Mail-Adresse angeben.');
  if (empty($in['privacy'])) fail('Bitte der Datenschutzerklärung zustimmen.');
  $fid = s($in, 'facilityId', 32); if ($fid !== '' && !q1("SELECT 1 FROM records WHERE id = ? AND kind = 'facility'", [$fid])) $fid = '';
  $fd = is_array($in['facility'] ?? null) ? $in['facility'] : [];
  $fac = ['name' => s($fd, 'name', 120), 'address' => s($fd, 'address', 200), 'phone' => s($fd, 'phone', 40), 'email' => s($fd, 'email', 120),
    'opName' => s($fd, 'opName', 80), 'opPhone' => s($fd, 'opPhone', 40), 'opEmail' => s($fd, 'opEmail', 120),
    'areas' => array_values(array_slice(array_filter(array_map(function ($x) { return cut((string)$x, 100); }, is_array($fd['areas'] ?? null) ? $fd['areas'] : []), 'strlen'), 0, 60))];
  if ($fac['name'] === '' || $fac['address'] === '' || !$fac['areas']) fail('Bitte die Angaben zu deinem Krankenhaus vollständig ausfüllen (Name, Adresse, Fachgebiete).');
  if ($fac['opEmail'] !== '' && !filter_var($fac['opEmail'], FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige E-Mail-Adresse der OP-Leitung angeben.');
  q('INSERT INTO signup_requests (id, first, last, username, pw_hash, email, fac_id, fac_data, ip, created) VALUES (?,?,?,?,?,?,?,?,?,?)',
    [nid(), $first, $last, $username, password_hash($pw, PASSWORD_DEFAULT), $email, $fid ?: null, json_encode($fac, JSON_UNESCAPED_UNICODE), client_ip(), gmdate('c')]);
  out();
}
case 'signup_decide': {
  $u = need('users_manage'); $r = q1('SELECT * FROM signup_requests WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Antrag nicht gefunden.', 404);
  if (empty($in['approve'])) { q('DELETE FROM signup_requests WHERE id = ?', [$r['id']]); out(); }
  if (q1('SELECT 1 FROM users WHERE username = ?', [$r['username']])) fail('Der Benutzername ist inzwischen vergeben.');
  db()->beginTransaction();
  $fd = json_decode($r['fac_data'], true) ?: []; $fid = $r['fac_id'];
  if ($fid && ($fr = q1("SELECT data FROM records WHERE id = ? AND kind = 'facility'", [$fid]))) {
    $d = json_decode($fr['data'], true) ?: []; foreach (['address', 'phone', 'email', 'opName', 'opPhone', 'opEmail'] as $k) if (trim((string)($d[$k] ?? '')) === '' && ($fd[$k] ?? '') !== '') $d[$k] = $fd[$k];
    $d['areas'] = array_values(array_unique(array_merge($d['areas'] ?? [], $fd['areas'] ?? []))); q('UPDATE records SET data = ?, updated = ? WHERE id = ?', [json_encode($d, JSON_UNESCAPED_UNICODE), now_iso(), $fid]);
  } else {
    $ex = q1("SELECT id FROM records WHERE kind = 'facility' AND lower(json_extract(data, '$.name')) = lower(?)", [$fd['name'] ?? '']);
    if ($ex) $fid = $ex['id']; else { $fid = nid(); q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'facility', NULL, ?, ?, ?, ?)", [$fid, json_encode(['name' => $fd['name'] ?? '', 'type' => 'intern', 'address' => $fd['address'] ?? '', 'phone' => $fd['phone'] ?? '', 'email' => $fd['email'] ?? '', 'opName' => $fd['opName'] ?? '', 'opPhone' => $fd['opPhone'] ?? '', 'opEmail' => $fd['opEmail'] ?? '', 'capacity' => 0, 'areas' => $fd['areas'] ?? [], 'note' => '', 'contacts' => []], JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]); }
  }
  $id = nid();
  q('INSERT INTO users (id, username, name, role, pw_hash, perms, active, created, email, folder_meta) VALUES (?,?,?,?,?,?,?,?,?,?)', [$id, $r['username'], trim($r['first'] . ' ' . $r['last']), 'schueler', $r['pw_hash'], '{}', 1, now_iso(), $r['email'], json_encode(['employer' => $fid])]);
  q('INSERT OR IGNORE INTO team_members (team_id, user_id) VALUES (?,?)', [pm_course(), $id]);
  q('DELETE FROM signup_requests WHERE id = ?', [$r['id']]); db()->commit();
  out(['id' => $id]);
}
case 'signatures_save': { $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); set_setting('signatures_enabled', !empty($in['on']) ? '1' : '0'); out(['on' => sig_on()]); }
case 'portal_mode_save': { $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); set_setting('portal_mode', ($in['mode'] ?? '') === 'school' ? 'school' : 'personal'); out(); }
case 'es_settings_save': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  $c = get_setting('easysoft', []); if (!is_array($c)) $c = [];
  $base = rtrim(s($in, 'base', 200), '/'); if ($base === '') $base = ES_DEFAULT_BASE;
  if (!es_base_ok($base)) fail('Bitte die easySoft-Adresse als https://… ohne Pfad angeben, z. B. ' . ES_DEFAULT_BASE);
  if (($c['base'] ?? '') !== $base) $c['ids'] = [];
  $c['base'] = $base; $c['enabled'] = !empty($in['enabled']); $c['days'] = max(0, min(60, (int)($in['days'] ?? 14))); unset($c['hours']);
  $c['past'] = max(7, min(400, (int)($in['past'] ?? 60))); $c['future'] = max(14, min(400, (int)($in['future'] ?? 180)));
  if (empty($c['cronKey']) || !empty($in['newCronKey'])) $c['cronKey'] = bin2hex(random_bytes(18));
  set_setting('easysoft', $c); out();
}
case 'es_link_save': {
  $u = need_login(); $cfg = es_cfg(); if (!$cfg['enabled']) fail('Die easySoft-Anbindung ist nicht eingerichtet.');
  $sid = es_target($u, $in); $old = es_link_row($sid);
  $user = s($in, 'username', 120); $pw = (string)($in['password'] ?? ''); if (strlen($pw) > 200) fail('Passwort zu lang.');
  if ($user === '' && $old) $user = $old['username']; if ($user === '') fail('Bitte deinen easySoft-Benutzernamen angeben.');
  if ($pw === '' && $old && $user === $old['username']) $pw = ms_dec($old['pw']); if ($pw === '') fail('Bitte dein easySoft-Passwort angeben.');
  $o = is_array($in['opts'] ?? null) ? $in['opts'] : [];
  $opts = ['noten' => !empty($o['noten']), 'fehlzeiten' => !empty($o['fehlzeiten']), 'einsaetze' => false, 'stundenplan' => !empty($o['stundenplan'])];
  /* Zugangsdaten zuerst prüfen – gespeichert wird nur, was sich anmelden kann */
  try { es_login(new EsClient($cfg['base']), $user, $pw); } catch (RuntimeException $e) { fail($e->getMessage()); }
  $vals = [$user, ms_enc($pw), json_encode($opts), $u['id']];
  if ($old) q('UPDATE es_links SET username = ?, pw = ?, opts = ?, set_by = ? WHERE user_id = ?', array_merge($vals, [$sid]));
  else q('INSERT INTO es_links (username, pw, opts, set_by, user_id, created) VALUES (?,?,?,?,?,?)', array_merge($vals, [$sid, now_iso()]));
  try { $r = es_sync($sid); } catch (RuntimeException $e) { q("UPDATE es_links SET last_status = ? WHERE user_id = ?", ['Fehler: ' . cut($e->getMessage(), 200), $sid]); fail('Verbunden, aber der erste Abgleich ist fehlgeschlagen: ' . $e->getMessage()); }
  out(['result' => $r]);
}
case 'es_sync': {
  $u = need_login(); $sid = es_target($u, $in); if (!($lr = es_link_row($sid))) fail('Es ist kein easySoft-Konto verbunden.');
  if (es_gap() > 0 && !empty($lr['last_sync']) && ($w = strtotime((string)$lr['last_sync']) + es_gap() * 60 - time()) > 0)
    fail('Gerade erst abgeglichen – bitte in ' . max(1, (int)ceil($w / 60)) . ' Min. erneut versuchen (schont den Server).', 429);
  try { $r = es_sync($sid); } catch (EsAuthError $e) { q("UPDATE es_links SET last_status = ? WHERE user_id = ?", ['Anmeldung: ' . cut($e->getMessage(), 200), $sid]); fail($e->getMessage()); }
  catch (RuntimeException $e) { q("UPDATE es_links SET last_status = ? WHERE user_id = ?", ['Fehler: ' . cut($e->getMessage(), 200), $sid]); fail($e->getMessage()); }
  out(['result' => $r]);
}
case 'es_unlink': {
  $u = need_login(); $sid = es_target($u, $in);
  q('DELETE FROM es_links WHERE user_id = ?', [$sid]); $n = 0;
  if (!empty($in['purge'])) {
    $n += db()->exec("DELETE FROM grades WHERE student_id = " . db()->quote($sid) . " AND ext_id LIKE 'es:%'");
    $n += db()->exec("DELETE FROM absences WHERE student_id = " . db()->quote($sid) . " AND ext_id LIKE 'es:%'");
    $n += db()->exec("DELETE FROM events WHERE created_by = " . db()->quote($sid) . " AND source = 'easysoft'");
    foreach (qa("SELECT id, data FROM records WHERE kind = 'placement' AND owner = ?", [$sid]) as $p) { $d = json_decode($p['data'], true) ?: []; if (($d['src'] ?? '') === 'easysoft') { q('DELETE FROM records WHERE id = ?', [$p['id']]); $n++; } }
  }
  out(['removed' => $n]);
}
case 'es_cron': {
  $c = es_cfg(); $key = (string)($_GET['key'] ?? '');
  if ($c['cronKey'] === '' || !hash_equals($c['cronKey'], $key)) fail('Ungültiger Schlüssel.', 403);
  if (!$c['enabled'] || $c['days'] === 0) out(['synced' => 0, 'note' => $c['days'] === 0 ? 'Nur manueller Abgleich eingestellt.' : '']);
  @set_time_limit(900); $n = 0; $err = 0; $lim = gmdate('Y-m-d\TH:i:s', time() - $c['days'] * 86400 + 3600);
  /* höchstens 5 Konten pro Aufruf, mit Pause – schont Portal- und easySoft-Server */
  foreach (qcol("SELECT l.user_id FROM es_links l JOIN users u ON u.id = l.user_id WHERE u.active = 1 AND (l.last_sync IS NULL OR l.last_sync < ?) AND l.last_status NOT LIKE 'Anmeldung:%' ORDER BY l.last_sync LIMIT 5", [$lim]) as $sid) {
    if ($n + $err > 0) sleep(3);
    try { es_sync($sid); $n++; } catch (EsAuthError $e) { q("UPDATE es_links SET last_status = ? WHERE user_id = ?", ['Anmeldung: ' . cut($e->getMessage(), 200), $sid]); $err++; }
    catch (RuntimeException $e) { q("UPDATE es_links SET last_status = ? WHERE user_id = ?", ['Fehler: ' . cut($e->getMessage(), 200), $sid]); $err++; }
  }
  out(['synced' => $n, 'errors' => $err]);
}
case 'ms_sync': {
  $u = need_login(); if (!ms_feature('calendar')) fail('Die Outlook-Kalendersynchronisation ist nicht eingerichtet.');
  try { $r = ms_sync($u['id']); } catch (RuntimeException $e) { fail($e->getMessage()); }
  out($r);
}
case 'ms_push': {
  $u = need_login(); if (!ms_feature('calendar') && !ms_feature('teams')) fail('Microsoft 365 ist nicht eingerichtet.');
  $e = q1('SELECT * FROM events WHERE id = ?', [s($in, 'id', 32)]); if (!$e) fail('Termin nicht gefunden.', 404);
  if (!event_can_edit($u, $e)) fail('Dafür fehlt dir die Berechtigung.', 403);
  if ($e['source'] === 'ms') fail('Dieser Termin stammt bereits aus Outlook.');
  $teams = !empty($in['teams']); if ($teams && !ms_feature('teams')) fail('Teams-Besprechungen sind nicht freigeschaltet.');
  try { $r = ms_push_event($u, $e['id'], $teams); } catch (RuntimeException $x) { fail($x->getMessage()); }
  out($r);
}
case 'ms_teams': {
  $u = need('comm_send'); if (!ms_feature('channels')) fail('Teams-Kanäle sind nicht freigeschaltet.');
  try {
    $teams = []; foreach (graph($u['id'], 'GET', '/me/joinedTeams?$select=id,displayName')['value'] ?? [] as $t) $teams[] = ['id' => $t['id'], 'name' => $t['displayName'] ?? ''];
    $tid = s($in, 'teamId', 80); $ch = [];
    if ($tid !== '') foreach (graph($u['id'], 'GET', '/teams/' . rawurlencode($tid) . '/channels?$select=id,displayName')['value'] ?? [] as $c) $ch[] = ['id' => $c['id'], 'name' => $c['displayName'] ?? ''];
  } catch (RuntimeException $e) { fail($e->getMessage()); }
  out(['teams' => $teams, 'channels' => $ch]);
}
case 'ms_drive_browse': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); if (!ms_feature('files')) fail('Die Dateisynchronisation ist nicht aktiviert.');
  $drive = s($in, 'driveId', 200); $item = s($in, 'itemId', 200);
  try {
    if ($drive === '') {
      $src = []; $d = graph($u['id'], 'GET', '/me/drive?$select=id,name'); $src[] = ['driveId' => $d['id'] ?? '', 'name' => 'Mein OneDrive', 'kind' => 'onedrive'];
      foreach ((graph($u['id'], 'GET', '/me/joinedTeams?$select=id,displayName')['value'] ?? []) as $t) { try { $g = graph($u['id'], 'GET', '/groups/' . rawurlencode($t['id']) . '/drive?$select=id,name'); if (!empty($g['id'])) $src[] = ['driveId' => $g['id'], 'name' => 'Team: ' . ($t['displayName'] ?? ''), 'kind' => 'team']; } catch (RuntimeException $e) {} }
      out(['sources' => $src]);
    }
    out(['items' => array_map('ms_fs_item', ms_fs_children($u['id'], $drive, $item))]);
  } catch (RuntimeException $e) { fail($e->getMessage()); }
}
case 'ms_filesync_save': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  $t = q1('SELECT id FROM teams WHERE id = ?', [s($in, 'teamId', 32)]); if (!$t) fail('Bitte einen Kurs wählen.');
  $items = []; foreach (array_slice(is_array($in['items'] ?? null) ? $in['items'] : [], 0, 50) as $x) { if (!is_array($x)) continue; $d = s($x, 'driveId', 200); $i = s($x, 'id', 200); if ($d === '' || $i === '') continue;
    $items[$d . ':' . $i] = ['driveId' => $d, 'id' => $i, 'name' => s($x, 'name', 200), 'folder' => !empty($x['folder']), 'path' => s($x, 'path', 400)]; }
  $c = get_setting('ms_filesync', []); if (!is_array($c)) $c = [];
  if (($c['teamId'] ?? '') !== '' && $c['teamId'] !== $t['id']) { foreach (qa("SELECT id, stored FROM files WHERE team_id = ? AND ms_item IS NOT NULL AND ms_item <> ''", [$c['teamId']]) as $f) { @unlink(DATA_DIR . '/files/' . basename($f['stored'])); q('DELETE FROM files WHERE id = ?', [$f['id']]); } q("DELETE FROM folders WHERE team_id = ? AND ms_item IS NOT NULL AND ms_item <> ''", [$c['teamId']]); }
  $c['teamId'] = $t['id']; $c['owner'] = $u['id']; $c['items'] = array_values($items); set_setting('ms_filesync', $c);
  $r = null; $err = ''; if ($items) { try { $r = ms_fs_run(); } catch (RuntimeException $e) { $err = $e->getMessage(); } }
  out(['result' => $r, 'error' => $err]);
}
case 'ms_filesync_run': { $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403); try { out(['result' => ms_fs_run()]); } catch (RuntimeException $e) { fail($e->getMessage()); } }
case 'ms_settings': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  $c = ms_cfg(); $links = qa('SELECT l.user_id, l.upn, l.last_sync, u.name, u.role FROM ms_links l JOIN users u ON u.id = l.user_id ORDER BY u.name');
  if (empty($c['cronKey'])) { $c['cronKey'] = bin2hex(random_bytes(16)); set_setting('ms', $c); }
  $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/'); $base = (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
  out(['cfg' => ['enabled' => !empty($c['enabled']), 'tenant' => $c['tenant'] ?? '', 'clientId' => $c['clientId'] ?? '', 'hasSecret' => !empty($c['secret']), 'features' => (object)($c['features'] ?? []), 'redirect' => $c['redirect'] ?? ''],
    'redirectUri' => ms_redirect_uri(), 'scopes' => ms_scopes(), 'cronUrl' => $base . '/api.php?action=ms_cron&key=' . $c['cronKey'], 'links' => $links, 'https' => is_https(), 'filesync' => ms_fs_cfg(), 'meLinked' => (bool)q1("SELECT 1 FROM ms_links WHERE user_id = ? AND tok <> ''", [$u['id']])]);
}
case 'ms_settings_save': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  $c = ms_cfg();
  $tenant = s($in, 'tenant', 120); if ($tenant !== '' && !preg_match('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[a-z0-9.-]+\.[a-z]{2,}|organizations|common)$/i', $tenant)) fail('Mandanten-ID: bitte die Verzeichnis-ID (GUID) oder die Domain angeben.');
  $cid = s($in, 'clientId', 60); if ($cid !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cid)) fail('Die Anwendungs-ID (Client-ID) muss eine GUID sein.');
  $sec = (string)($in['secret'] ?? ''); if ($sec !== '') { if (strlen($sec) > 200) fail('Ungültiger geheimer Clientschlüssel.'); $c['secret'] = ms_enc($sec); }
  if (!empty($in['clearSecret'])) unset($c['secret']);
  $red = s($in, 'redirect', 300); if ($red !== '' && !preg_match('#^https?://[^\s]+/ms-callback\.php$#', $red)) fail('Die Umleitungs-URI muss auf …/ms-callback.php enden.');
  $f = []; foreach (MS_FEATURES as $k) $f[$k] = !empty($in['features'][$k]);
  $c = array_merge($c, ['enabled' => !empty($in['enabled']), 'tenant' => $tenant, 'clientId' => $cid, 'features' => $f, 'redirect' => $red]);
  if (!empty($c['enabled']) && ($tenant === '' || $cid === '' || empty($c['secret']))) fail('Zum Aktivieren bitte Mandanten-ID, Anwendungs-ID und geheimen Clientschlüssel eintragen.');
  set_setting('ms', $c); out();
}
case 'ms_test': {
  $u = need_login(); if (!is_super($u)) fail('Nur für die Verwaltung.', 403);
  $c = ms_cfg(); if (empty($c['tenant']) || empty($c['clientId']) || empty($c['secret'])) fail('Bitte zuerst Mandanten-ID, Anwendungs-ID und Schlüssel speichern.');
  try { ms_token_req(['grant_type' => 'client_credentials', 'scope' => 'https://graph.microsoft.com/.default']); } catch (RuntimeException $e) { fail($e->getMessage()); }
  out(['message' => 'Verbindung erfolgreich: Mandant, Anwendungs-ID und Schlüssel sind gültig.']);
}
case 'ms_cron': {
  $c = ms_cfg(); $key = (string)($_GET['key'] ?? '');
  if (empty($c['cronKey']) || !hash_equals($c['cronKey'], $key)) fail('Ungültiger Schlüssel.', 403);
  $fs = null; if (ms_feature('files')) { $fc = ms_fs_cfg(); if ($fc['items'] && (!$fc['lastSync'] || strtotime($fc['lastSync']) < time() - 1800)) { try { $fs = ms_fs_run(); } catch (RuntimeException $e) { $fs = ['error' => $e->getMessage()]; } } }
  if (!ms_feature('calendar')) out(['synced' => 0, 'files' => $fs]);
  @set_time_limit(300); $n = 0; $err = 0;
  foreach (qcol("SELECT l.user_id FROM ms_links l JOIN users u ON u.id = l.user_id WHERE u.active = 1 AND l.tok <> '' AND u.role <> 'schueler'") as $uid) { try { ms_sync($uid); $n++; } catch (RuntimeException $e) { $err++; } }
  out(['synced' => $n, 'errors' => $err, 'files' => $fs]);
}

/* ===== Status & Ersteinrichtung ===== */
case 'status': {
  $setup = (int)q1('SELECT COUNT(*) c FROM users')['c'] === 0;
  $u = current_user();
  $br = brand(); out(['setupNeeded' => $setup, 'loggedIn' => (bool)$u, 'https' => is_https(), 'version' => APP_VERSION, 'brand' => ['name' => $br['name'], 'logo' => $br['logo'], 'logoV' => $br['logoV'], 'color' => $br['color'], 'appLogo' => $br['appLogo'], 'appLogoV' => $br['appLogoV'], 'appName' => $br['appName']], 'msLogin' => ms_feature('login'), 'signup' => pm() && !$setup, 'privacyV' => privacy_cfg()['v']]);
}
case 'setup': {
  if ((int)q1('SELECT COUNT(*) c FROM users')['c'] > 0) fail('Die Ersteinrichtung wurde bereits abgeschlossen.', 403);
  $name = s($in, 'name', 80, 'Name');
  $username = strtolower(s($in, 'username', 40, 'Benutzername'));
  $pw = (string)($in['password'] ?? '');
  if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) fail('Benutzername: mind. 3 Zeichen, nur a–z, 0–9, Punkt, Binde- und Unterstrich.');
  if (!pw_ok($pw)) fail('Das Passwort muss mind. 8 Zeichen sowie Buchstaben und Ziffern enthalten.');
  $id = nid();
  q('INSERT INTO users (id, username, name, role, pw_hash, perms, active, created) VALUES (?,?,?,?,?,?,1,?)',
    [$id, $username, $name, 'admin', password_hash($pw, PASSWORD_DEFAULT), json_encode(ROLE_DEFAULTS['admin']), now_iso()]);
  start_session($id, false);
  out();
}

/* ===== Anmeldung ===== */
case 'login': {
  $username = strtolower(s($in, 'username', 40));
  $pw = (string)($in['password'] ?? '');
  $role = s($in, 'role', 20);
  if ($username === '' || $pw === '') fail('Bitte Benutzername und Passwort eingeben.');
  $win = time() - LOCK_WINDOW;
  $fu = q1('SELECT COUNT(*) c, MIN(at) m FROM login_attempts WHERE username = ? AND at > ?', [$username, $win]);
  $fi = q1('SELECT COUNT(*) c, MIN(at) m FROM login_attempts WHERE ip = ? AND at > ?', [client_ip(), $win]);
  if ((int)$fu['c'] >= LOCK_USER || (int)$fi['c'] >= LOCK_IP) {
    $oldest = (int)$fu['c'] >= LOCK_USER ? (int)$fu['m'] : (int)$fi['m'];
    $retry = max(1, $oldest + LOCK_WINDOW - time());
    fail('Zu viele Fehlversuche. Die Anmeldung ist vorübergehend gesperrt.', 429, ['retryAfter' => $retry]);
  }
  $r = q1('SELECT * FROM users WHERE username = ?', [$username]);
  $hash = $r ? $r['pw_hash'] : password_hash('kein-konto', PASSWORD_DEFAULT); // gleiche Rechenzeit, verrät keine Konten
  if (!$r && ($sr = q1('SELECT pw_hash FROM signup_requests WHERE username = ?', [$username])) && password_verify($pw, $sr['pw_hash'])) fail('Dein Konto wurde beantragt und wartet noch auf die Freischaltung durch die Verwaltung.', 403);
  if (!password_verify($pw, $hash) || !$r) {
    q('INSERT INTO login_attempts (username, ip, at) VALUES (?,?,?)', [$username, client_ip(), time()]);
    $left = LOCK_USER - ((int)$fu['c'] + 1);
    if ($left <= 0) fail('Zu viele Fehlversuche. Die Anmeldung ist vorübergehend gesperrt.', 429, ['retryAfter' => LOCK_WINDOW]);
    fail('Benutzername oder Passwort ist falsch. (' . $left . ($left === 1 ? ' Versuch' : ' Versuche') . ' übrig)', 401, ['left' => $left]);
  }
  if (!(int)$r['active']) fail('Dieses Konto ist deaktiviert. Bitte wende dich an die Verwaltung.', 403);
  if ($role !== '' && $role !== $r['role']) fail('Dieses Konto gehört zum Bereich „' . ROLE_NAMES[$r['role']] . '“. Bitte wähle oben den passenden Bereich.', 403);
  if (password_needs_rehash($r['pw_hash'], PASSWORD_DEFAULT)) q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $r['id']]);
  q('DELETE FROM login_attempts WHERE username = ?', [$username]);
  start_session($r['id'], !empty($in['remember']));
  out();
}
case 'logout': {
  $tok = (string)($_COOKIE[COOKIE_NAME] ?? '');
  if ($tok !== '') q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $tok)]);
  set_sess_cookie('', time() - 3600);
  out();
}
case 'forgot': {
  $n = q1("SELECT COUNT(*) c FROM login_attempts WHERE username = '#forgot' AND ip = ? AND at > ?", [client_ip(), time() - 3600]);
  if ((int)$n['c'] >= 5) fail('Zu viele Anfragen. Bitte später erneut versuchen.', 429);
  q("INSERT INTO login_attempts (username, ip, at) VALUES ('#forgot', ?, ?)", [client_ip(), time()]);
  $who = trim(s($in, 'username', 120, 'Benutzername')); $lw = mb_strtolower($who);
  /* Benutzername, E-Mail-Adresse oder vollständiger Name */
  $r = q1('SELECT id FROM users WHERE active = 1 AND (lower(username) = ? OR (email <> \'\' AND lower(email) = ?))', [$lw, $lw]);
  if (!$r) { $c = array_values(array_filter(qa('SELECT id, name FROM users WHERE active = 1'), function ($x) use ($lw) { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $x['name']))) === preg_replace('/\s+/u', ' ', $lw); })); if (count($c) === 1) $r = $c[0]; }
  if ($r) {
    if (q1('SELECT 1 FROM pw_requests WHERE user_id = ?', [$r['id']])) q('UPDATE pw_requests SET note = ?, date = ? WHERE user_id = ?', [s($in, 'note', 160), now_iso(), $r['id']]);
    else q('INSERT INTO pw_requests (id, user_id, note, date) VALUES (?,?,?,?)', [nid(), $r['id'], s($in, 'note', 160), now_iso()]);
  }
  out(); // gleiche Antwort für existierende und unbekannte Konten
}

/* ===== Daten lesen ===== */
case 'state': {   // v55: Prüfsumme – hat sich nichts geändert, wird nur „unverändert“ gemeldet statt aller Daten
  $u = need_login(); $j = json_encode(snapshot($u), JSON_UNESCAPED_UNICODE); $h = substr(md5($j), 0, 16);
  if (($_GET['h'] ?? '') === $h) { echo '{"ok":true,"same":true,"h":"' . $h . '"}'; exit; }
  send_json('{"ok":true,"h":"' . $h . '","data":' . $j . '}'); exit;
}

case 'pw_change': {
  $u = need_login();
  if (!password_verify((string)($in['old'] ?? ''), $u['pw_hash'])) fail('Das aktuelle Passwort ist falsch.');
  $n = (string)($in['new'] ?? '');
  if (!pw_ok($n)) fail('Mind. 8 Zeichen, Buchstaben und Ziffern.');
  q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($n, PASSWORD_DEFAULT), $u['id']]);
  $cur = hash('sha256', (string)($_COOKIE[COOKIE_NAME] ?? ''));
  q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$u['id'], $cur]); // andere Geräte abmelden
  out();
}

/* ===== Stundenplan ===== */
case 'tt_save': {
  $u = need('timetable_edit');
  $id = s($in, 'id', 32);
  $team = team_or_fail(s($in, 'teamId', 32, 'Kurs'));
  $day = (int)($in['day'] ?? -1); $slot = (int)($in['slot'] ?? -1);
  if ($day < 0 || $day > 4 || $slot < 0 || $slot >= count(slots())) fail('Ungültiger Tag oder ungültige Stunde.');
  $subject = s($in, 'subject', 80, 'Fach');
  $teacher = s($in, 'teacherId', 32);
  if ($teacher !== '' && !q1("SELECT 1 FROM users WHERE id = ? AND role IN ('lehrer','admin','developer')", [$teacher])) fail('Ungültige Lehrkraft.');
  $week = wk($in);
  $clash = q1('SELECT subject FROM timetable WHERE team_id = ? AND week = ? AND day = ? AND slot = ? AND id <> ?', [$team['id'], $week, $day, $slot, $id]);
  if ($clash) fail('In diesem Zeitfenster ist bereits „' . $clash['subject'] . '“ eingetragen.');
  $status = s($in, 'status', 20); if (!in_array($status, TT_STATUS, true)) $status = '';
  $unit = s($in, 'unitId', 32); if ($unit !== '' && !q1("SELECT 1 FROM records WHERE id = ? AND kind = 'cunit'", [$unit])) $unit = '';
  $ext = $teacher === '' ? s($in, 'extTeacher', 80) : ''; $room = s($in, 'room', 40); $color = color_in($in, 'color');
  if ($status === 'lernfrei') { $teacher = ''; $ext = ''; $unit = ''; $room = ''; $color = ''; }
  $vals = [$team['id'], $day, $slot, $subject, $teacher ?: null, $room, s($in, 'note', 120), $week, $status, $color, $unit ?: null, $ext];
  if ($id !== '') {
    if (!q1('SELECT 1 FROM timetable WHERE id = ?', [$id])) fail('Eintrag nicht gefunden.', 404);
    q('UPDATE timetable SET team_id=?, day=?, slot=?, subject=?, teacher_id=?, room=?, note=?, week=?, status=?, color=?, unit_id=?, ext_teacher=? WHERE id = ?', array_merge($vals, [$id]));
  } else q('INSERT INTO timetable (team_id, day, slot, subject, teacher_id, room, note, week, status, color, unit_id, ext_teacher, id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [nid()]));
  out();
}
case 'tt_move': {
  need('timetable_edit');
  $r = q1('SELECT * FROM timetable WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Eintrag nicht gefunden.', 404);
  $day = (int)($in['day'] ?? -1); $slot = (int)($in['slot'] ?? -1);
  if ($day < 0 || $day > 4 || $slot < 0 || $slot >= count(slots())) fail('Ungültiges Zeitfenster.');
  $week = isset($in['week']) ? wk($in) : $r['week'];
  $clash = q1('SELECT subject FROM timetable WHERE team_id = ? AND week = ? AND day = ? AND slot = ? AND id <> ?', [$r['team_id'], $week, $day, $slot, $r['id']]);
  if ($clash) fail('In diesem Zeitfenster ist bereits „' . $clash['subject'] . '“ eingetragen.');
  if (!empty($in['copy'])) q('INSERT INTO timetable (id, team_id, day, slot, subject, teacher_id, room, note, week, status, color, unit_id, ext_teacher) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [nid(), $r['team_id'], $day, $slot, $r['subject'], $r['teacher_id'], $r['room'], $r['note'], $week, $r['status'], $r['color'], $r['unit_id'], $r['ext_teacher'] ?? '']);
  else q('UPDATE timetable SET day = ?, slot = ?, week = ? WHERE id = ?', [$day, $slot, $week, $r['id']]);
  out();
}
case 'tt_bulk': {
  need('timetable_edit');
  $items = is_array($in['items'] ?? null) ? $in['items'] : []; if (!$items || count($items) > 800) fail('Bitte 1 bis 800 Stunden auf einmal planen.');
  $team = team_or_fail(s($in, 'teamId', 32, 'Kurs'));
  $subject = s($in, 'subject', 80, 'Fach'); $teacher = s($in, 'teacherId', 32);
  if ($teacher !== '' && !q1("SELECT 1 FROM users WHERE id = ? AND role IN ('lehrer','admin','developer')", [$teacher])) fail('Ungültige Lehrkraft.');
  $unit = s($in, 'unitId', 32); if ($unit !== '' && !q1("SELECT 1 FROM records WHERE id = ? AND kind = 'cunit'", [$unit])) $unit = '';
  $room = s($in, 'room', 40); $note = s($in, 'note', 120); $color = color_in($in, 'color'); $n = 0; $skip = [];
  $ext = $teacher === '' ? s($in, 'extTeacher', 80) : ''; $status = s($in, 'status', 20) === 'lernfrei' ? 'lernfrei' : '';
  if ($status === 'lernfrei') { $teacher = ''; $ext = ''; $unit = ''; $room = ''; $color = ''; }
  db()->beginTransaction();
  foreach ($items as $it) {
    if (!is_array($it)) continue; $w = (string)($it['week'] ?? ''); $day = (int)($it['day'] ?? -1); $slot = (int)($it['slot'] ?? -1);
    if (!week_ok($w) || $day < 0 || $day > 4 || $slot < 0 || $slot >= count(slots())) continue;
    if (q1('SELECT 1 FROM timetable WHERE team_id = ? AND week = ? AND day = ? AND slot = ?', [$team['id'], $w, $day, $slot])) { $skip[] = $w . '/' . $day . '/' . $slot; continue; }
    q('INSERT INTO timetable (id, team_id, day, slot, subject, teacher_id, room, note, week, status, color, unit_id, ext_teacher) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [nid(), $team['id'], $day, $slot, $subject, $teacher ?: null, $room, $note, $w, $status, $color, $unit ?: null, $ext]);
    $n++;
  }
  db()->commit();
  out(['saved' => $n, 'skipped' => count($skip)]);
}
case 'rec_save': {
  $u = need_login(); $kind = s($in, 'kind', 20); if (!isset(REC[$kind])) fail('Unbekannte Art.');
  $data = rec_clean($kind, is_array($in['data'] ?? null) ? $in['data'] : []);
  if ($kind === 'epblock') {
    if (!in_array($data['type'], ['urlaub', 'schule', 'frei'], true)) fail('Unbekannte Art.');
    if ($data['to'] < $data['from']) fail('Das Ende liegt vor dem Beginn.');
    if ($data['teamId'] !== '') { if (!q1('SELECT 1 FROM teams WHERE id = ?', [$data['teamId']])) fail('Kurs nicht gefunden.'); $data['studentId'] = ''; }
    elseif ($data['studentId'] !== '') student_or_fail($data['studentId']); else fail('Bitte einen Kurs oder eine*n Azubi wählen.');
  }
  if ($kind === 'facility') foreach (['email' => 'E-Mail-Adresse', 'opEmail' => 'E-Mail-Adresse der OP-Leitung'] as $k => $l) if (($data[$k] ?? '') !== '' && !filter_var($data[$k], FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige ' . $l . ' angeben.');
  if (in_array($kind, COLLAB_KINDS, true)) {
    if ($kind === 'hkitem') { if (!in_array($data['type'], HK_TYPES, true)) fail('Unbekannte Art.');
      if (q1("SELECT 1 FROM records WHERE kind = 'hkitem' AND id <> ? AND json_extract(data, '$.facilityId') = ? AND json_extract(data, '$.type') = ? AND lower(json_extract(data, '$.name')) = lower(?)", [s($in, 'id', 32), $data['facilityId'], $data['type'], $data['name']])) fail('„' . $data['name'] . '“ gibt es für dieses Krankenhaus schon.'); }
    if ($kind === 'richtkarte') { $its = [];
      foreach (array_slice(is_array($data['items']) ? $data['items'] : [], 0, 300) as $it) { if (!is_array($it)) continue; $t = (string)($it['type'] ?? ''); $n = cut(trim((string)($it['name'] ?? '')), 120); if (!in_array($t, HK_TYPES, true) || $n === '') continue;
        $its[] = ['type' => $t, 'name' => $n, 'qty' => cut(trim((string)($it['qty'] ?? '')), 20), 'note' => cut(trim((string)($it['note'] ?? '')), 200)]; }
      $data['items'] = $its; }
    $oid0 = s($in, 'id', 32); $old0 = $oid0 !== '' ? q1('SELECT * FROM records WHERE id = ? AND kind = ?', [$oid0, $kind]) : null;
    $data['author'] = $old0 ? ((json_decode($old0['data'], true) ?: [])['author'] ?? '') : $u['id']; if ($kind === 'richtkarte') $data['editor'] = $u['id'];
  }
  if (in_array($kind, AUTHOR_KINDS, true)) {
    if ($kind === 'opstd' && !in_array($data['type'], OPSTD_TYPES, true)) $data['type'] = 'info';
    if ($kind === 'instrument' && !in_array($data['cat'], INST_CATS, true)) $data['cat'] = 'sonstiges';
    $oid0 = s($in, 'id', 32); $old0 = $oid0 !== '' ? q1('SELECT * FROM records WHERE id = ? AND kind = ?', [$oid0, $kind]) : null;
    $data['author'] = $old0 ? ((json_decode($old0['data'], true) ?: [])['author'] ?? '') : $u['id'];
    if ($old0 && $u['role'] === 'schueler' && $data['author'] !== $u['id']) fail('Nur die Person, die den Eintrag erstellt hat, kann ihn ändern.', 403);
  }
  if (!rec_can($u, $kind, 'w', $data)) fail('Dafür fehlt dir die Berechtigung.', 403);
  $id = s($in, 'id', 32); $owner = ($data['studentId'] ?? '') !== '' ? $data['studentId'] : null;
  if ($id !== '') {
    $old = q1('SELECT * FROM records WHERE id = ? AND kind = ?', [$id, $kind]); if (!$old) fail('Eintrag nicht gefunden.', 404);
    if (!rec_can($u, $kind, 'w', json_decode($old['data'], true) ?: [])) fail('Dafür fehlt dir die Berechtigung.', 403);
    if ($kind === 'placement') { $od = json_decode($old['data'], true) ?: []; if (($od['src'] ?? '') === 'easysoft') { $data['src'] = 'easysoft'; $data['extId'] = $od['extId'] ?? ''; $data['edited'] = true; } }
    q('UPDATE records SET data = ?, owner = ?, updated = ?, by_id = ? WHERE id = ?', [json_encode($data, JSON_UNESCAPED_UNICODE), $owner, now_iso(), $u['id'], $id]);
  } else { $id = nid(); q('INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?,?,?,?,?,?,?)', [$id, $kind, $owner, json_encode($data, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]); }
  out(['id' => $id]);
}
case 'curriculum_bulk': {
  $u = need('curriculum_edit');
  $units = is_array($in['units'] ?? null) ? $in['units'] : []; if (count($units) > 600) fail('Zu viele Einheiten.');
  db()->beginTransaction();
  $cd = rec_clean('curriculum', is_array($in['curriculum'] ?? null) ? $in['curriculum'] : []); $cid = nid();
  q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'curriculum', NULL, ?, ?, ?, ?)", [$cid, json_encode($cd, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]);
  $map = []; $n = 0;
  foreach ($units as $un) {
    if (!is_array($un)) continue; $key = (string)($un['key'] ?? ''); $pk = (string)($un['parentKey'] ?? '');
    $un['curriculumId'] = $cid; $un['parentId'] = $pk !== '' ? ($map[$pk] ?? '') : '';
    $d = rec_clean('cunit', $un); $id = nid(); if ($key !== '') $map[$key] = $id;
    q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'cunit', NULL, ?, ?, ?, ?)", [$id, json_encode($d, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]); $n++;
  }
  db()->commit(); out(['id' => $cid, 'units' => $n]);
}
case 'space_leave': {
  $u = need_login(); $t = need_team_access($u, s($in, 'id', 32)); if (!is_space($t)) fail('Nur Spaces kann man selbst verlassen.');
  q('DELETE FROM team_members WHERE team_id = ? AND user_id = ?', [$t['id'], $u['id']]);
  $left = qcol('SELECT user_id FROM team_members WHERE team_id = ?', [$t['id']]);
  if (!$left) { foreach (qcol('SELECT stored FROM files WHERE team_id = ?', [$t['id']]) as $f) @unlink(DATA_DIR . '/files/' . basename($f)); q('DELETE FROM teams WHERE id = ?', [$t['id']]); out(['deleted' => true]); }
  if ($t['owner'] === $u['id']) q('UPDATE teams SET owner = ? WHERE id = ?', [$left[0], $t['id']]);
  out(['deleted' => false]);
}
case 'react': {   // v54: Reaktion an/aus
  $u = need_login(); $tg = social_target($u, s($in, 'target', 20)); $e = (string)($in['emoji'] ?? '');
  if (!in_array($e, REACT_EMOJI, true)) fail('Ungültige Reaktion.');
  if (q1('SELECT 1 FROM reactions WHERE target = ? AND user_id = ? AND emoji = ?', [$tg, $u['id'], $e])) q('DELETE FROM reactions WHERE target = ? AND user_id = ? AND emoji = ?', [$tg, $u['id'], $e]);
  else q('INSERT INTO reactions (target, user_id, emoji, at) VALUES (?,?,?,?)', [$tg, $u['id'], $e, now_iso()]);
  out();
}
case 'comment_add': {
  $u = need_login(); $tg = social_target($u, s($in, 'target', 20)); $txt = trim(s($in, 'text', 2000, 'Kommentar'));
  if (q1('SELECT COUNT(*) n FROM comments WHERE user_id = ? AND created > ?', [$u['id'], gmdate('Y-m-d\TH:i:s', time() - 60)])['n'] >= 20) fail('Bitte kurz warten – zu viele Kommentare in kurzer Zeit.', 429);
  q('INSERT INTO comments (id, target, user_id, text, created) VALUES (?,?,?,?,?)', [nid(), $tg, $u['id'], $txt, now_iso()]); out();
}
case 'comment_del': {
  $u = need_login(); $c = q1('SELECT * FROM comments WHERE id = ?', [s($in, 'id', 32)]); if (!$c) fail('Kommentar nicht gefunden.', 404);
  $ok = $c['user_id'] === $u['id'] || is_super($u);
  if (!$ok && str_starts_with($c['target'], 'p:')) { $p = q1('SELECT * FROM posts WHERE id = ?', [substr($c['target'], 2)]); if ($p && ($p['author_id'] === $u['id'] || can_manage_team($u, team_or_fail($p['team_id'])))) $ok = true; }
  if (!$ok) fail('Dafür fehlt dir die Berechtigung.', 403);
  q('DELETE FROM comments WHERE id = ?', [$c['id']]); out();
}
case 'kudos_add': {
  $u = need_login(); $to = s($in, 'to', 32);
  if ($to === $u['id']) fail('Kudos kannst du nur anderen geben 😉');
  if (!q1('SELECT 1 FROM users WHERE id = ? AND active = 1', [$to])) fail('Bitte eine Person auswählen.');
  $tag = s($in, 'tag', 20); if (!in_array($tag, KUDOS_TAGS, true)) $tag = 'danke';
  q('INSERT INTO kudos (id, from_id, to_id, tag, text, created) VALUES (?,?,?,?,?,?)', [nid(), $u['id'], $to, $tag, trim(s($in, 'text', 500, 'Nachricht')), now_iso()]); out();
}
case 'kudos_del': {
  $u = need_login(); $k = q1('SELECT * FROM kudos WHERE id = ?', [s($in, 'id', 32)]); if (!$k) fail('Nicht gefunden.', 404);
  if ($k['from_id'] !== $u['id'] && $k['to_id'] !== $u['id'] && !is_super($u)) fail('Dafür fehlt dir die Berechtigung.', 403);
  q('DELETE FROM kudos WHERE id = ?', [$k['id']]); q('DELETE FROM reactions WHERE target = ?', ['k:' . $k['id']]); out();
}
case 'qa_ask': {
  $u = need_login(); $id = s($in, 'id', 32);
  $title = trim(s($in, 'title', 160, 'Frage')); $body = trim(s($in, 'body', 4000)); $tag = s($in, 'tag', 30);
  if ($id !== '') { $q0 = q1('SELECT * FROM qa_q WHERE id = ?', [$id]); if (!$q0) fail('Frage nicht gefunden.', 404); if ($q0['author_id'] !== $u['id'] && !is_super($u)) fail('Dafür fehlt dir die Berechtigung.', 403); q('UPDATE qa_q SET title = ?, body = ?, tag = ? WHERE id = ?', [$title, $body, $tag, $id]); out(['id' => $id]); }
  $id = nid(); q('INSERT INTO qa_q (id, author_id, title, body, tag, created) VALUES (?,?,?,?,?,?)', [$id, $u['id'], $title, $body, $tag, now_iso()]); out(['id' => $id]);
}
case 'qa_del': {
  $u = need_login(); $q0 = q1('SELECT * FROM qa_q WHERE id = ?', [s($in, 'id', 32)]); if (!$q0) fail('Frage nicht gefunden.', 404);
  if ($q0['author_id'] !== $u['id'] && !is_super($u)) fail('Dafür fehlt dir die Berechtigung.', 403);
  $aids = qcol('SELECT id FROM qa_a WHERE q_id = ?', [$q0['id']]); $tg = array_merge(['q:' . $q0['id']], array_map(fn($a) => 'a:' . $a, $aids));
  q('DELETE FROM reactions WHERE target IN (' . inq($tg) . ')', $tg); q('DELETE FROM qa_q WHERE id = ?', [$q0['id']]); out();
}
case 'qa_answer': {
  $u = need_login(); $q0 = q1('SELECT * FROM qa_q WHERE id = ?', [s($in, 'qId', 32)]); if (!$q0) fail('Frage nicht gefunden.', 404);
  $id = nid(); q('INSERT INTO qa_a (id, q_id, author_id, body, created) VALUES (?,?,?,?,?)', [$id, $q0['id'], $u['id'], trim(s($in, 'body', 4000, 'Antwort')), now_iso()]); out(['id' => $id]);
}
case 'qa_answer_del': {
  $u = need_login(); $a = q1('SELECT * FROM qa_a WHERE id = ?', [s($in, 'id', 32)]); if (!$a) fail('Antwort nicht gefunden.', 404);
  if ($a['author_id'] !== $u['id'] && !is_super($u)) fail('Dafür fehlt dir die Berechtigung.', 403);
  q('UPDATE qa_q SET solved = NULL WHERE solved = ?', [$a['id']]); q('DELETE FROM reactions WHERE target = ?', ['a:' . $a['id']]); q('DELETE FROM qa_a WHERE id = ?', [$a['id']]); out();
}
case 'qa_solve': {
  $u = need_login(); $q0 = q1('SELECT * FROM qa_q WHERE id = ?', [s($in, 'qId', 32)]); if (!$q0) fail('Frage nicht gefunden.', 404);
  if ($q0['author_id'] !== $u['id'] && !is_super($u)) fail('Nur wer die Frage gestellt hat, kann sie als gelöst markieren.', 403);
  $aid = s($in, 'answerId', 32); if ($aid !== '' && !q1('SELECT 1 FROM qa_a WHERE id = ? AND q_id = ?', [$aid, $q0['id']])) fail('Antwort nicht gefunden.', 404);
  q('UPDATE qa_q SET solved = ? WHERE id = ?', [$aid !== '' ? $aid : null, $q0['id']]); out();
}
case 'todo_save': {   // Spaces: gemeinsame To-do-Liste
  $u = need_login(); $id = s($in, 'id', 32);
  if ($id !== '') { $td = q1('SELECT * FROM space_todos WHERE id = ?', [$id]); if (!$td) fail('Aufgabe nicht gefunden.', 404); $t = need_team_access($u, $td['team_id']); }
  else $t = need_team_access($u, s($in, 'teamId', 32));
  $text = trim(s($in, 'text', 300, 'Aufgabe')); $due = s($in, 'due', 10); if ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) fail('Ungültiges Datum.');
  $as = s($in, 'assignee', 32); if ($as !== '' && !is_member($t['id'], $as)) fail('Die Person ist kein Mitglied.');
  if ($id !== '') q('UPDATE space_todos SET text = ?, due = ?, assignee = ? WHERE id = ?', [$text, $due ?: null, $as ?: null, $id]);
  else { $id = nid(); $mx = (int)(q1('SELECT MAX(sort) m FROM space_todos WHERE team_id = ?', [$t['id']])['m'] ?? 0); q('INSERT INTO space_todos (id, team_id, text, due, assignee, created_by, created, sort) VALUES (?,?,?,?,?,?,?,?)', [$id, $t['id'], $text, $due ?: null, $as ?: null, $u['id'], now_iso(), $mx + 1]); }
  out(['id' => $id]);
}
case 'todo_toggle': {
  $u = need_login(); $td = q1('SELECT * FROM space_todos WHERE id = ?', [s($in, 'id', 32)]); if (!$td) fail('Aufgabe nicht gefunden.', 404); need_team_access($u, $td['team_id']);
  $d = !empty($in['done']); q('UPDATE space_todos SET done = ?, done_by = ?, done_at = ? WHERE id = ?', [$d ? 1 : 0, $d ? $u['id'] : null, $d ? now_iso() : null, $td['id']]); out();
}
case 'todo_del': {
  $u = need_login(); $td = q1('SELECT * FROM space_todos WHERE id = ?', [s($in, 'id', 32)]); if (!$td) fail('Aufgabe nicht gefunden.', 404); need_team_access($u, $td['team_id']);
  q('DELETE FROM space_todos WHERE id = ?', [$td['id']]); out();
}
case 'note_save': {   // Spaces: gemeinsame Notizen mit Schutz vor gleichzeitigem Überschreiben
  $u = need_login(); $t = need_team_access($u, s($in, 'teamId', 32)); $body = (string)($in['body'] ?? ''); if (mb_strlen($body) > 50000) fail('Die Notiz ist zu lang (max. 50.000 Zeichen).');
  $cur = q1('SELECT * FROM space_notes WHERE team_id = ?', [$t['id']]); $base = (string)($in['base'] ?? '');
  if ($cur && ($cur['updated'] ?? '') !== $base && empty($in['force'])) { http_response_code(409); echo json_encode(['ok' => false, 'error' => 'Die Notizen wurden in der Zwischenzeit von ' . (user_name($cur['updated_by']) ?: 'jemand anderem') . ' geändert.', 'conflict' => ['body' => $cur['body'], 'updated' => $cur['updated'], 'by' => $cur['updated_by']]], JSON_UNESCAPED_UNICODE); exit; }
  $now = now_iso();
  if ($cur) q('UPDATE space_notes SET body = ?, updated = ?, updated_by = ? WHERE team_id = ?', [$body, $now, $u['id'], $t['id']]);
  else q('INSERT INTO space_notes (team_id, body, updated, updated_by) VALUES (?,?,?,?)', [$t['id'], $body, $now, $u['id']]);
  out(['updated' => $now]);
}
case 'wiki_list': { need_login(); out(['v' => wiki_version(), 'rows' => wiki_rows()]); }
case 'wiki_save': {   // Wissen & OP: alle dürfen ergänzen und verbessern
  $u = need_login(); $id = s($in, 'id', 32); $cat = s($in, 'cat', 20); if (!in_array($cat, WIKI_CATS, true)) fail('Ungültige Kategorie.');
  $title = trim(s($in, 'title', 160, 'Titel')); $body = (string)($in['body'] ?? ''); if (mb_strlen($body) > 30000) fail('Der Text ist zu lang.'); $tags = trim(s($in, 'tags', 200));
  if ($cat !== 'glossar' && trim($body) === '') fail('Bitte einen Text eingeben.');
  if ($cat === 'glossar' && trim($body) === '') fail('Bitte eine Erklärung eingeben.');
  if ($id !== '') { if (!q1('SELECT 1 FROM wiki WHERE id = ?', [$id])) fail('Eintrag nicht gefunden.', 404); q('UPDATE wiki SET cat = ?, title = ?, body = ?, tags = ?, updated_by = ?, updated = ? WHERE id = ?', [$cat, $title, $body, $tags, $u['id'], now_iso(), $id]); }
  else { if ($cat === 'glossar' && q1('SELECT 1 FROM wiki WHERE cat = ? AND lower(title) = lower(?)', ['glossar', $title])) fail('Diesen Begriff gibt es schon.'); $id = nid(); q('INSERT INTO wiki (id, cat, title, body, tags, created_by, created, updated_by, updated) VALUES (?,?,?,?,?,?,?,?,?)', [$id, $cat, $title, $body, $tags, $u['id'], now_iso(), $u['id'], now_iso()]); }
  out(['id' => $id]);
}
case 'wiki_del': {
  $u = need_login(); $w = q1('SELECT * FROM wiki WHERE id = ?', [s($in, 'id', 32)]); if (!$w) fail('Eintrag nicht gefunden.', 404);
  if (!is_super($u) && ($w['seed'] || $w['created_by'] !== $u['id'])) fail('Löschen können nur die Verfasser*in und die Verwaltung.', 403);
  q('DELETE FROM wiki WHERE id = ?', [$w['id']]); out();
}
case 'plan_extract': {   // v53: Text aus hochgeladenem Einsatzplan (PDF) lesen – die Datei wird nicht gespeichert
  $u = need_login();
  if (empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) fail('Die Datei ist zu groß für die Servereinstellungen des Hosters.', 413);
  $f = $_FILES['file'] ?? null; if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('Bitte eine Datei auswählen.');
  if ($f['size'] > 20 * 1048576) fail('Die Datei ist zu groß (max. 20 MB).');
  $bin = file_get_contents($f['tmp_name']); if (strncmp($bin, '%PDF', 4) !== 0) fail('Das ist keine PDF-Datei.');
  $txt = pdf_text($bin);
  out(['text' => cut($txt, 200000)]);
}
case 'placements_delete': {   // v53: mehrere Einsätze auf einmal löschen
  $u = need_login(); $ids = array_values(array_unique(array_filter(array_map('strval', is_array($in['ids'] ?? null) ? $in['ids'] : []))));
  if (!$ids) fail('Keine Einsätze ausgewählt.'); if (count($ids) > 1000) fail('Zu viele Einsätze auf einmal.');
  $del = 0; $denied = 0;
  db()->beginTransaction();
  try {
    foreach ($ids as $id) {
      $old = q1("SELECT * FROM records WHERE id = ? AND kind = 'placement'", [substr($id, 0, 32)]); if (!$old) continue;
      $od = json_decode($old['data'], true) ?: [];
      if (!rec_can($u, 'placement', 'w', $od)) { $denied++; continue; }
      if (($od['src'] ?? '') === 'easysoft') es_tomb_add((string)$od['studentId'], 'es:' . substr((string)($od['extId'] ?? ''), 3));
      q('DELETE FROM records WHERE id = ?', [$old['id']]); $del++;
    }
    db()->commit();
  } catch (Throwable $e) { db()->rollBack(); throw $e; }
  if (!$del && $denied) fail('Dafür fehlt dir die Berechtigung.', 403);
  out(['deleted' => $del, 'denied' => $denied]);
}
case 'rec_delete': {
  $u = need_login(); $kind = s($in, 'kind', 20); if (!isset(REC[$kind])) fail('Unbekannte Art.');
  $old = q1('SELECT * FROM records WHERE id = ? AND kind = ?', [s($in, 'id', 32), $kind]); if (!$old) fail('Eintrag nicht gefunden.', 404);
  if (!rec_can($u, $kind, 'w', json_decode($old['data'], true) ?: [])) fail('Dafür fehlt dir die Berechtigung.', 403);
  if (in_array($kind, COLLAB_KINDS, true) && $u['role'] === 'schueler' && ((json_decode($old['data'], true) ?: [])['author'] ?? '') !== $u['id']) fail('Löschen kann nur, wer den Eintrag angelegt hat (oder die Verwaltung).', 403);
  if ($kind === 'curriculum') { q("DELETE FROM records WHERE kind = 'cunit' AND json_extract(data, '$.curriculumId') = ?", [$old['id']]); }
  if ($kind === 'cunit') { q('UPDATE timetable SET unit_id = NULL WHERE unit_id = ?', [$old['id']]); q("DELETE FROM records WHERE kind = 'cunit' AND json_extract(data, '$.parentId') = ?", [$old['id']]); }
  if ($kind === 'facility' && q1("SELECT 1 FROM records WHERE kind = 'placement' AND json_extract(data, '$.facilityId') = ?", [$old['id']])) fail('Für diese Einrichtung sind noch Einsätze geplant.');
  if ($kind === 'placement') { $od = json_decode($old['data'], true) ?: []; if (($od['src'] ?? '') === 'easysoft') es_tomb_add((string)$od['studentId'], 'es:' . substr((string)($od['extId'] ?? ''), 3)); }
  if ($kind === 'facility' && q1("SELECT 1 FROM records WHERE kind IN ('opstd', 'richtkarte', 'hkitem') AND json_extract(data, '$.facilityId') = ?", [$old['id']])) fail('Für dieses Krankenhaus sind noch OP-Standards, Richtkarten oder Siebe/Materialien/Geräte hinterlegt.');
  if ($kind === 'applicant' || in_array($kind, AUTHOR_KINDS, true)) foreach (qa("SELECT * FROM rfiles WHERE owner_kind = ? AND owner_id = ?", [$kind, $old['id']]) as $f) { @unlink(DATA_DIR . '/files/' . basename($f['stored'])); q('DELETE FROM rfiles WHERE id = ?', [$f['id']]); }
  q('DELETE FROM records WHERE id = ?', [$old['id']]);
  out();
}
case 'rfile_upload': {
  $u = need_login();
  if (empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) fail('Die Datei ist zu groß für die Servereinstellungen des Hosters.', 413);
  $ok = s($_POST, 'ownerKind', 20); $oid = s($_POST, 'ownerId', 32); rfile_owner_ok($u, $ok, $oid, true);
  $cat = s($_POST, 'category', 40); $f = $_FILES['files'] ?? null; if (!$f) fail('Keine Datei empfangen.');
  if (in_array($ok, AUTHOR_KINDS, true) && (int)(q1('SELECT COUNT(*) c FROM rfiles WHERE owner_kind = ? AND owner_id = ?', [$ok, $oid])['c'] ?? 0) + count((array)$f['name']) > 30) fail('Pro Eintrag sind höchstens 30 Bilder möglich.');
  $names = (array)$f['name']; $tmps = (array)$f['tmp_name']; $errs = (array)$f['error']; $sizes = (array)$f['size']; $n = 0; $errors = [];
  foreach ($names as $i => $orig) {
    $name = cut(trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', basename((string)$orig)) ?? ''), 200) ?: 'datei';
    if ((int)$errs[$i] !== UPLOAD_ERR_OK || (int)$sizes[$i] > MAX_UPLOAD_MB * 1048576) { $errors[] = "„{$name}“ konnte nicht hochgeladen werden."; continue; }
    $stored = bin2hex(random_bytes(16)); if (!move_uploaded_file($tmps[$i], DATA_DIR . '/files/' . $stored)) { $errors[] = "„{$name}“ konnte nicht gespeichert werden."; continue; }
    $mime = 'application/octet-stream'; if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, DATA_DIR . '/files/' . $stored) ?: $mime; finfo_close($fi); }
    if ($ok === 'book' && $mime !== 'application/pdf') { @unlink(DATA_DIR . '/files/' . $stored); $errors[] = "„{$name}“ ist kein PDF – Bücher bitte als PDF hochladen (nur PDFs lassen sich im Portal lesen)."; continue; }
    if ((in_array($ok, AUTHOR_KINDS, true) || $ok === 'bookcover') && !in_array($mime, RFILE_INLINE_IMG, true)) { @unlink(DATA_DIR . '/files/' . $stored); $errors[] = "„{$name}“ ist kein Bild (JPG, PNG, GIF oder WebP)."; continue; }
    q('INSERT INTO rfiles (id, owner_kind, owner_id, name, category, size, mime, stored, by_id, date) VALUES (?,?,?,?,?,?,?,?,?,?)', [nid(), $ok, $oid, $name, $cat, (int)$sizes[$i], $mime, $stored, $u['id'], now_iso()]); $n++;
  }
  out(['saved' => $n, 'errors' => $errors]);
}
case 'rfile': {
  $u = need_login(); $f = q1('SELECT * FROM rfiles WHERE id = ?', [(string)($_GET['id'] ?? '')]); if (!$f) fail('Datei nicht gefunden.', 404);
  rfile_owner_ok($u, $f['owner_kind'], $f['owner_id'], false);
  $path = DATA_DIR . '/files/' . basename($f['stored']); if (!is_file($path)) fail('Die Datei fehlt auf dem Server.', 404);
  $bookRO = $f['owner_kind'] === 'book' && !books_admin($u);
  if ($bookRO) { /* Bücher: nur Ansicht im Portal, kein Download */
    $dest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
    if (empty($_GET['inline']) || $f['mime'] !== 'application/pdf' || ($dest !== '' && !in_array($dest, ['iframe', 'embed', 'object'], true))) fail('Bücher können nur im Portal gelesen werden.', 403);
  }
  $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $f['name']);
  $inl = !empty($_GET['inline']) && (in_array($f['mime'], RFILE_INLINE_IMG, true) || $f['mime'] === 'application/pdf');
  header('Content-Type: ' . ($inl ? $f['mime'] : 'application/octet-stream')); header('Content-Length: ' . filesize($path)); header('X-Content-Type-Options: nosniff');
  if ($inl) { header('X-Frame-Options: SAMEORIGIN'); header($f['mime'] === 'application/pdf' ? "Content-Security-Policy: frame-ancestors 'self'" : "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'; sandbox"); header('Cache-Control: private, max-age=3600'); }
  if ($bookRO) header('Cache-Control: no-store, private');
  header('Content-Disposition: ' . ($inl ? 'inline' : 'attachment') . ($bookRO ? '' : "; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($f['name'])));
  while (ob_get_level()) ob_end_clean(); readfile($path); exit;
}
case 'img_convert': {
  need_login(); $f = $_FILES['file'] ?? null;
  if ((!$f && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) || ($f && in_array((int)$f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true))) fail('Das Foto ist zu groß für die Upload-Einstellungen des Servers (siehe LIESMICH.txt, .user.ini).', 413);
  if (!$f || (int)$f['error'] !== UPLOAD_ERR_OK) fail('Das Foto konnte nicht hochgeladen werden.');
  if ((int)$f['size'] > 30 * 1048576) fail('Das Foto ist zu groß (max. 30 MB).');
  $h = (string)file_get_contents($f['tmp_name'], false, null, 0, 32); if (!is_heic_bin($h)) fail('Die Datei ist kein HEIC/HEIF-Foto.');
  @set_time_limit(120); $jpg = heic_to_jpeg($f['tmp_name']);
  if ($jpg === null) fail('HEIC-Fotos kann dieser Server leider nicht umwandeln, und dein Browser auch nicht. Bitte das Foto in Safari bzw. am iPhone hochladen – oder am iPhone unter Einstellungen → Kamera → Formate „Maximale Kompatibilität“ wählen bzw. das Bild als JPG exportieren.', 415);
  header('Content-Type: image/jpeg'); header('Content-Length: ' . strlen($jpg)); header('Cache-Control: no-store'); while (ob_get_level()) ob_end_clean(); echo $jpg; exit;
}
case 'cash_cfg_save': {
  $u = need('cash_manage'); $c = cash_cfg();
  if (array_key_exists('soll', $in)) $c['soll'] = cents_in($in['soll']);
  if (array_key_exists('purpose', $in)) $c['purpose'] = s($in, 'purpose', 160);
  if (array_key_exists('mode', $in)) {
    $c['mode'] = ($in['mode'] ?? '') === 'monthly' ? 'monthly' : 'fix';
    if ($c['mode'] === 'monthly') {
      $c['rate'] = cents_in($in['rate'] ?? ''); if ($c['rate'] <= 0) fail('Bitte den monatlichen Beitrag angeben.');
      $st = s($in, 'start', 7); $en = s($in, 'end', 7);
      if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $st)) fail('Bitte den Startmonat angeben.');
      if ($en !== '' && (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $en) || $en < $st)) fail('Der Endmonat muss nach dem Startmonat liegen.');
      $c['start'] = $st; $c['end'] = $en;
    }
  }
  if (!empty($in['studentId'])) { $sid = s($in, 'studentId', 32); if (!q1("SELECT 1 FROM users WHERE id = ? AND role = 'schueler'", [$sid])) fail('Schüler*in nicht gefunden.', 404);
    $key = ($c['mode'] ?? 'fix') === 'monthly' ? 'overRate' : 'over'; if (!is_array($c[$key] ?? null)) $c[$key] = [];
    if (($in['studentSoll'] ?? null) === null || $in['studentSoll'] === '') unset($c[$key][$sid]); else $c[$key][$sid] = cents_in($in['studentSoll']); }
  set_setting('cash_cfg', $c); out();
}
case 'cash_save': {
  $u = need('cash_manage'); $id = s($in, 'id', 32);
  $kind = s($in, 'kind', 20); if (!in_array($kind, CASH_KINDS, true)) fail('Ungültige Buchungsart.');
  $amt = cents_in($in['amount'] ?? ''); if ($amt <= 0) fail('Bitte einen Betrag größer als 0 angeben.');
  $date = s($in, 'date', 10); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
  $sid = null; $title = s($in, 'title', 120); $note = s($in, 'note', 500);
  if ($kind === 'zahlung') { $sid = s($in, 'studentId', 32); if (!q1("SELECT 1 FROM users WHERE id = ? AND role = 'schueler'", [$sid])) fail('Bitte eine Schülerin / einen Schüler auswählen.'); if ($title === '') $title = 'Einzahlung'; }
  elseif ($title === '') fail('Bitte angeben, wofür (z. B. Leergut, Geschenk).');
  if ($id !== '') { if (!q1('SELECT 1 FROM cash_tx WHERE id = ?', [$id])) fail('Buchung nicht gefunden.', 404);
    q('UPDATE cash_tx SET kind = ?, student_id = ?, amount = ?, date = ?, title = ?, note = ?, by_id = ? WHERE id = ?', [$kind, $sid, $amt, $date, $title, $note, $u['id'], $id]); }
  else q('INSERT INTO cash_tx (id, kind, student_id, amount, date, title, note, by_id, created) VALUES (?,?,?,?,?,?,?,?,?)', [nid(), $kind, $sid, $amt, $date, $title, $note, $u['id'], now_iso()]);
  out();
}
case 'cash_delete': { need('cash_manage'); q('DELETE FROM cash_tx WHERE id = ?', [s($in, 'id', 32)]); out(); }
case 'inst_img_url': {
  $u = need_login(); $oid = s($in, 'id', 32); rfile_owner_ok($u, 'instrument', $oid, true);
  if ((int)(q1("SELECT COUNT(*) c FROM rfiles WHERE owner_kind = 'instrument' AND owner_id = ?", [$oid])['c'] ?? 0) >= 30) fail('Pro Instrument sind höchstens 30 Fotos möglich.');
  $name = commons_name(s($in, 'url', 1000)); if ($name === '') fail('Bitte einen Link zu einem Bild auf Wikimedia Commons oder Wikipedia einfügen (z. B. https://commons.wikimedia.org/wiki/File:…).');
  if (q1("SELECT 1 FROM rfiles WHERE owner_kind = 'instrument' AND owner_id = ? AND name = ?", [$oid, $name])) fail('Dieses Bild ist bei diesem Instrument schon vorhanden.');
  $f = commons_fetch($name);
  $stored = bin2hex(random_bytes(16)); $path = DATA_DIR . '/files/' . $stored; if (@file_put_contents($path, $f['bin']) === false) fail('Das Bild konnte nicht gespeichert werden.');
  $mime = 'application/octet-stream'; if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, $path) ?: $mime; finfo_close($fi); }
  if (!in_array($mime, RFILE_INLINE_IMG, true)) { @unlink($path); fail('Die Datei ist kein unterstütztes Bild (JPG, PNG, GIF, WebP).'); }
  q('INSERT INTO rfiles (id, owner_kind, owner_id, name, category, size, mime, stored, by_id, date) VALUES (?,?,?,?,?,?,?,?,?,?)', [nid(), 'instrument', $oid, $name, cut($f['credit'] . "\t" . $f['link'], 600), strlen($f['bin']), $mime, $stored, $u['id'], now_iso()]);
  out(['credit' => $f['credit']]);
}
case 'book_meta': {
  $u = need_login(); if (!books_admin($u)) fail('Dafür fehlt dir die Berechtigung „Anatomie-Bücher verwalten“.', 403);
  $f = q1("SELECT * FROM rfiles WHERE id = ? AND owner_kind = 'book'", [s($in, 'id', 32)]); if (!$f) fail('Buch nicht gefunden.', 404);
  $title = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', s($in, 'title', 150)) ?? ''); if ($title === '') fail('Bitte einen Titel angeben.');
  $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)); $name = $ext !== '' && !preg_match('/\.' . preg_quote($ext, '/') . '$/i', $title) ? $title . '.' . $ext : $title;
  q('UPDATE rfiles SET name = ?, category = ? WHERE id = ?', [cut($name, 200), s($in, 'topic', 40) ?: 'Allgemein', $f['id']]); out();
}
case 'rfile_delete': {
  $u = need_login(); $f = q1('SELECT * FROM rfiles WHERE id = ?', [s($in, 'id', 32)]); if (!$f) fail('Datei nicht gefunden.', 404);
  rfile_owner_ok($u, $f['owner_kind'], $f['owner_id'], true);
  if ($f['owner_kind'] === 'instrument' && $f['by_id'] !== $u['id'] && !is_super($u) && !can($u, 'placements_edit')) { $r = q1("SELECT data FROM records WHERE id = ? AND kind = 'instrument'", [$f['owner_id']]); if (((json_decode($r['data'] ?? '', true) ?: [])['author'] ?? '') !== $u['id']) fail('Dieses Foto kann nur entfernen, wer es hochgeladen hat.', 403); }
  if ($f['owner_kind'] === 'book') foreach (qa("SELECT * FROM rfiles WHERE owner_kind = 'bookcover' AND owner_id = ?", [$f['id']]) as $c) { @unlink(DATA_DIR . '/files/' . basename($c['stored'])); q('DELETE FROM rfiles WHERE id = ?', [$c['id']]); }
  @unlink(DATA_DIR . '/files/' . basename($f['stored'])); q('DELETE FROM rfiles WHERE id = ?', [$f['id']]); out();
}
case 'applicant_convert': {
  $u = need('applicants_manage'); if (!can($u, 'users_manage')) fail('Zum Anlegen eines Schülerkontos ist zusätzlich die Benutzerverwaltung nötig.', 403);
  $r = q1("SELECT * FROM records WHERE id = ? AND kind = 'applicant'", [s($in, 'id', 32)]); if (!$r) fail('Bewerbung nicht gefunden.', 404);
  $d = json_decode($r['data'], true) ?: []; if (!empty($d['studentId'])) fail('Diese Bewerbung wurde bereits übernommen.');
  $username = strtolower(s($in, 'username', 40, 'Benutzername')); if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) fail('Benutzername: mind. 3 Zeichen, nur a–z, 0–9, Punkt, Binde- und Unterstrich.');
  if (q1('SELECT 1 FROM users WHERE username = ?', [$username])) fail('Dieser Benutzername ist bereits vergeben.');
  $pw = (string)($in['password'] ?? ''); if (!pw_ok($pw)) fail('Das Passwort muss mind. 8 Zeichen sowie Buchstaben und Ziffern enthalten.');
  $team = s($in, 'teamId', 32); if ($team !== '' && !q1('SELECT 1 FROM teams WHERE id = ?', [$team])) $team = '';
  $email = (string)($d['email'] ?? ''); if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
  db()->beginTransaction(); $sid = nid();
  q('INSERT INTO users (id, username, name, role, pw_hash, perms, active, created, email) VALUES (?,?,?,?,?,?,?,?,?)', [$sid, $username, $d['name'], 'schueler', password_hash($pw, PASSWORD_DEFAULT), '{}', 1, now_iso(), $email]);
  if ($team !== '') q('INSERT OR IGNORE INTO team_members (team_id, user_id) VALUES (?,?)', [$team, $sid]);
  q("UPDATE rfiles SET owner_kind = 'student', owner_id = ? WHERE owner_kind = 'applicant' AND owner_id = ?", [$sid, $r['id']]);
  $d['studentId'] = $sid; $d['status'] = 'übernommen';
  q('UPDATE records SET data = ?, updated = ? WHERE id = ?', [json_encode($d, JSON_UNESCAPED_UNICODE), now_iso(), $r['id']]);
  db()->commit(); out(['studentId' => $sid]);
}
case 'comm_send': {
  $u = need('comm_send');
  $ids = array_values(array_unique(array_filter(array_map('strval', is_array($in['recipients'] ?? null) ? $in['recipients'] : []))));
  $chan = is_array($in['teamsChannel'] ?? null) ? $in['teamsChannel'] : null;
  if ((!$ids && !$chan) || count($ids) > 1000) fail('Bitte Empfänger*innen auswählen.');
  $subject = s($in, 'subject', 200); $body = cut((string)($in['body'] ?? ''), 20000); if (trim($body) === '') fail('Bitte einen Text eingeben.');
  $portal = !empty($in['portal']); $mailOn = !empty($in['email']); $msMail = !empty($in['msMail']) && ms_feature('mail');
  if (!$portal && !$mailOn && !$msMail && !$chan) fail('Bitte mindestens einen Versandweg wählen.');
  if ($msMail || $chan) { if (!q1("SELECT 1 FROM ms_links WHERE user_id = ? AND tok <> ''", [$u['id']])) fail('Für den Versand über Microsoft 365 bitte zuerst im Profil dein Microsoft-Konto verbinden.'); @set_time_limit(600); }
  $canMail = defined('MAIL_FROM') && MAIL_FROM !== '' && function_exists('mail'); $nms = 0; $msErr = '';
  $chanOk = false;
  if ($chan) { if (!ms_feature('channels')) fail('Teams-Kanäle sind nicht freigeschaltet.');
    $html = ($subject !== '' ? '<p><b>' . htmlspecialchars(fill_tpl($subject, ['absender' => $u['name'], 'datum' => date('d.m.Y'), 'schule' => brand()['name']]), ENT_QUOTES) . '</b></p>' : '') . nl2br(htmlspecialchars(fill_tpl($body, ['absender' => $u['name'], 'datum' => date('d.m.Y'), 'schule' => brand()['name'], 'vorname' => '', 'nachname' => '', 'name' => '', 'kurs' => '', 'benutzername' => '']), ENT_QUOTES));
    try { graph($u['id'], 'POST', '/teams/' . rawurlencode((string)($chan['teamId'] ?? '')) . '/channels/' . rawurlencode((string)($chan['channelId'] ?? '')) . '/messages', ['body' => ['contentType' => 'html', 'content' => $html]]); $chanOk = true; }
    catch (RuntimeException $x) { fail('Teams-Kanal: ' . $x->getMessage()); } }
  $rows = qa('SELECT * FROM users WHERE id IN (' . inq($ids) . ') AND active = 1', $ids); $np = 0; $nm = 0; $nomail = 0;
  $teamNames = []; foreach (qa('SELECT tm.user_id, t.name FROM team_members tm JOIN teams t ON t.id = tm.team_id WHERE t.parent_id IS NULL OR t.parent_id = \'\'') as $tr) $teamNames[$tr['user_id']][] = $tr['name'];
  foreach ($rows as $r) {
    $parts = preg_split('/\s+/', trim($r['name'])); $vars = ['vorname' => $parts[0] ?? '', 'nachname' => count($parts) > 1 ? end($parts) : '', 'name' => $r['name'], 'benutzername' => $r['username'],
      'kurs' => implode(', ', $teamNames[$r['id']] ?? []), 'datum' => date('d.m.Y'), 'absender' => $u['name'], 'schule' => brand()['name']];
    $txt = fill_tpl($body, $vars); $sub = fill_tpl($subject, $vars);
    if ($portal && $r['id'] !== $u['id']) { q('INSERT INTO dms (id, from_id, to_id, text, date, read) VALUES (?,?,?,?,?,0)', [nid(), $u['id'], $r['id'], cut(($sub !== '' ? $sub . "\n\n" : '') . $txt, 4000), now_iso()]); $np++; }
    if ($msMail) {
      if (!filter_var($r['email'] ?? '', FILTER_VALIDATE_EMAIL)) $nomail++;
      else { try { graph($u['id'], 'POST', '/me/sendMail', ['message' => ['subject' => $sub ?: 'Nachricht', 'body' => ['contentType' => 'text', 'content' => $txt], 'toRecipients' => [['emailAddress' => ['address' => $r['email'], 'name' => $r['name']]]]], 'saveToSentItems' => true]); $nms++; }
        catch (RuntimeException $x) { $nomail++; $msErr = $x->getMessage(); } }
    }
    if ($mailOn && !$msMail) {
      if (!$canMail || !filter_var($r['email'] ?? '', FILTER_VALIDATE_EMAIL)) { $nomail++; continue; }
      $hdr = 'From: ' . MAIL_FROM . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
      if (@mail($r['email'], '=?UTF-8?B?' . base64_encode($sub ?: 'Nachricht') . '?=', $txt, $hdr)) $nm++; else $nomail++;
    }
  }
  q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'commlog', NULL, ?, ?, ?, ?)", [nid(), json_encode(['subject' => $subject, 'count' => count($rows), 'portal' => $np, 'email' => $nm, 'failed' => $nomail, 'channels' => array_values(array_filter([$portal ? 'Portal' : '', $mailOn && !$msMail ? 'E-Mail' : '', $msMail ? 'Outlook' : '', $chanOk ? 'Teams-Kanal' : '']))], JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]);
  out(['portal' => $np, 'email' => $nm + $nms, 'failed' => $nomail, 'mailReady' => $canMail || $msMail, 'channel' => $chanOk, 'msError' => $msErr]);
}
case 'import_rows': {
  $u = need_login(); $type = s($in, 'type', 20); $rows = is_array($in['rows'] ?? null) ? array_values($in['rows']) : [];
  if (!$rows || count($rows) > 500) fail('Bitte 1 bis 500 Zeilen pro Durchgang senden.');
  $need = ['schueler' => 'users_manage', 'lehrer' => 'users_manage', 'noten' => 'grades_edit', 'fehlzeiten' => 'absences_edit', 'einsaetze' => 'placements_edit', 'einrichtungen' => 'placements_edit', 'bewerber' => 'applicants_manage', 'stundenplan' => 'timetable_edit', 'termine' => '', 'praxisanleitungen' => 'placements_edit'];
  if (!array_key_exists($type, $need)) fail('Unbekannte Importart.'); if ($need[$type] !== '' && !can($u, $need[$type])) fail('Dafür fehlt dir die Berechtigung.', 403);
  $res = ['created' => 0, 'skipped' => 0, 'errors' => [], 'accounts' => []];
  $student = function ($ref) { $ref = trim((string)$ref); if ($ref === '') return null;
    $r = q1("SELECT * FROM users WHERE role = 'schueler' AND (id = ? OR username = ? COLLATE NOCASE)", [$ref, $ref]); if ($r) return $r;
    $cands = [$ref]; if (strpos($ref, ',') !== false) { [$a, $b] = array_map('trim', explode(',', $ref, 2)); $cands[] = $b . ' ' . $a; }
    foreach ($cands as $c) { $m = qa("SELECT * FROM users WHERE role = 'schueler' AND lower(name) = lower(?)", [preg_replace('/\s+/', ' ', $c)]); if (count($m) === 1) return $m[0]; }
    return null; };
  $teacher = function ($ref) { $ref = trim((string)$ref); if ($ref === '') return null; $m = qa("SELECT * FROM users WHERE role <> 'schueler' AND (id = ? OR username = ? COLLATE NOCASE OR lower(name) = lower(?) OR lower(name) LIKE lower(?))", [$ref, $ref, $ref, '%' . $ref]); return count($m) === 1 ? $m[0] : null; };
  $course = function ($name) use ($u) { $name = cut(trim((string)$name), 60); if ($name === '') return null; $t = q1("SELECT * FROM teams WHERE lower(name) = lower(?) AND (parent_id IS NULL OR parent_id = '')", [$name]);
    if ($t) return $t['id']; $id = nid(); q("INSERT INTO teams (id, name, description, owner, created) VALUES (?, ?, 'Aus Datenübernahme angelegt', ?, ?)", [$id, $name, $u['id'], now_iso()]); return $id; };
  $dt = function ($v) { $v = trim((string)$v); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; };
  $err = function ($i, $m) use (&$res) { $res['skipped']++; if (count($res['errors']) < 200) $res['errors'][] = ['row' => $i, 'msg' => $m]; };
  db()->beginTransaction();
  foreach ($rows as $i => $r) {
    if (!is_array($r)) continue; $n = (int)($r['_row'] ?? $i + 1);
    try {
    if ($type === 'schueler' || $type === 'lehrer') {
      $name = cut(trim(preg_replace('/\s+/', ' ', (string)($r['name'] ?? ''))), 80); if ($name === '') { $err($n, 'Name fehlt'); continue; }
      $role = $type === 'schueler' ? 'schueler' : (in_array($r['role'] ?? '', ['admin', 'lehrer'], true) ? $r['role'] : 'lehrer');
      $email = trim((string)($r['email'] ?? '')); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
      $ex = q1('SELECT * FROM users WHERE lower(name) = lower(?) AND role = ?', [$name, $role]);
      if (!$ex && !empty($r['username'])) $ex = q1('SELECT * FROM users WHERE username = ? COLLATE NOCASE', [$r['username']]);
      if ($ex) { $uid = $ex['id']; if ($email !== '' && ($ex['email'] ?? '') === '') q('UPDATE users SET email = ? WHERE id = ?', [$email, $uid]); $res['skipped']++; }
      else {
        $base = strtolower(preg_replace('/[^a-z0-9._-]/', '', (string)($r['username'] ?? '')));
        if (strlen($base) < 3) { $t = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', str_replace(['ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü', 'ß'], ['ae', 'oe', 'ue', 'Ae', 'Oe', 'Ue', 'ss'], $name)) ?: $name;
          $p = preg_split('/\s+/', strtolower(preg_replace('/[^A-Za-z ]/', '', $t))); $base = count($p) > 1 ? $p[0] . '.' . end($p) : ($p[0] ?: 'user'); }
        $un = $base; for ($k = 2; q1('SELECT 1 FROM users WHERE username = ?', [$un]); $k++) $un = $base . $k;
        $pw = ''; $al = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ'; for ($k = 0; $k < 8; $k++) $pw .= $al[random_int(0, strlen($al) - 1)]; $pw .= random_int(10, 99);
        $uid = nid(); q('INSERT INTO users (id, username, name, role, pw_hash, perms, active, created, email) VALUES (?,?,?,?,?,?,?,?,?)', [$uid, $un, $name, $role, password_hash($pw, PASSWORD_DEFAULT), '{}', 1, now_iso(), $email]);
        $res['created']++; $res['accounts'][] = ['name' => $name, 'username' => $un, 'password' => $pw, 'course' => (string)($r['course'] ?? '')];
      }
      foreach (array_filter(array_map('trim', explode(',', (string)($r['course'] ?? '')))) as $cn) { $tid = $course($cn); q('INSERT OR IGNORE INTO team_members (team_id, user_id) VALUES (?,?)', [$tid, $uid]);
        $pk = program_from_text((string)($r['program'] ?? '')); if ($pk !== '') { $tpm = team_programs(); if (empty($tpm[$tid])) { $tpm[$tid] = $pk; set_setting('team_programs', (object)$tpm); } } }
      if ($type === 'schueler' && trim((string)($r['employer'] ?? '')) !== '') { $m = folder_meta(q1('SELECT folder_meta FROM users WHERE id = ?', [$uid])); if (empty($m['employer'])) { $m['employer'] = facility_find_or_create((string)$r['employer'], $u); q('UPDATE users SET folder_meta = ? WHERE id = ?', [json_encode($m), $uid]); } }
      if ($type === 'schueler' && !empty($r['birthdate']) && $dt($r['birthdate'])) { $m = folder_meta(q1('SELECT folder_meta FROM users WHERE id = ?', [$uid])); $m['birthdate'] = $dt($r['birthdate']); q('UPDATE users SET folder_meta = ? WHERE id = ?', [json_encode($m), $uid]); }
    } elseif ($type === 'noten') {
      $st = $student($r['student'] ?? ''); if (!$st) { $err($n, 'Schüler*in „' . cut((string)($r['student'] ?? ''), 60) . '“ nicht gefunden'); continue; }
      $kind = ($r['kind'] ?? '') === 'praxis' ? 'praxis' : 'noten'; $key = cut(trim((string)($r['subject'] ?? '')), 80); $val = (float)str_replace(',', '.', (string)($r['value'] ?? ''));
      $date = $dt($r['date'] ?? '') ?: date('Y-m-d'); if ($key === '' || $val < 1 || $val > 6) { $err($n, 'Fach oder Note ungültig'); continue; }
      $type2 = cut(trim((string)($r['type'] ?? '')), 60) ?: ($kind === 'praxis' ? 'Praxisbeurteilung (Einsatz)' : 'Klausur'); $w = (float)str_replace(',', '.', (string)($r['weight'] ?? 1)); if ($w <= 0 || $w > 10) $w = 1;
      if (q1('SELECT 1 FROM grades WHERE kind = ? AND student_id = ? AND gkey = ? AND value = ? AND date = ? AND type = ?', [$kind, $st['id'], $key, $val, $date, $type2])) { $res['skipped']++; continue; }
      $ks = (int)($r['ks'] ?? 0); if ($ks < 0 || $ks > 30) $ks = 0;
      q('INSERT INTO grades (id, kind, student_id, gkey, type, value, weight, date, comment, assessor, by_id, updated, ks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [nid(), $kind, $st['id'], $key, $type2, $val, $w, $date, cut((string)($r['comment'] ?? ''), 500), cut((string)($r['assessor'] ?? ''), 80), $u['id'], now_iso(), $kind === 'noten' ? $ks : 0]);
      $res['created']++;
    } elseif ($type === 'fehlzeiten') {
      $st = $student($r['student'] ?? ''); if (!$st) { $err($n, 'Schüler*in nicht gefunden'); continue; }
      $from = $dt($r['from'] ?? ''); $to = $dt($r['to'] ?? '') ?: $from; if ($from === '' || $to < $from) { $err($n, 'Datum ungültig'); continue; }
      $atype = in_array($r['type'] ?? '', ABS_TYPES, true) ? $r['type'] : 'Krank'; $area = ($r['area'] ?? '') === 'Praxis' ? 'Praxis' : 'Theorie';
      if (q1("SELECT 1 FROM absences WHERE student_id = ? AND from_d = ? AND to_d = ? AND area = ?", [$st['id'], $from, $to, $area])) { $res['skipped']++; continue; }
      $h = (float)str_replace(',', '.', (string)($r['hours'] ?? '')); if ($h <= 0) $h = workdays_php($from, $to) * 8;
      q("INSERT INTO absences (id, student_id, from_d, to_d, type, area, note, by_id, updated, status, hours) VALUES (?,?,?,?,?,?,?,?,?,'confirmed',?)", [nid(), $st['id'], $from, $to, $atype, $area, cut((string)($r['note'] ?? ''), 300), $u['id'], now_iso(), $h]);
      $res['created']++;
    } elseif ($type === 'einrichtungen' || $type === 'einsaetze') {
      $fname = cut(trim((string)($r['facility'] ?? '')), 120); if ($fname === '') { $err($n, 'Einrichtung fehlt'); continue; }
      $f = q1("SELECT * FROM records WHERE kind = 'facility' AND lower(json_extract(data, '$.name')) = lower(?)", [$fname]);
      if (!$f) { $fd = ['name' => $fname, 'type' => ($r['ftype'] ?? '') === 'extern' ? 'extern' : 'intern', 'address' => cut((string)($r['address'] ?? ''), 200), 'phone' => cut((string)($r['phone'] ?? ''), 40), 'email' => cut((string)($r['email'] ?? ''), 120), 'capacity' => (int)($r['capacity'] ?? 0), 'areas' => [], 'note' => '', 'contacts' => []];
        $fid = nid(); q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'facility', NULL, ?, ?, ?, ?)", [$fid, json_encode($fd, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]); $f = q1('SELECT * FROM records WHERE id = ?', [$fid]); if ($type === 'einrichtungen') $res['created']++; }
      elseif ($type === 'einrichtungen') $res['skipped']++;
      $fd = json_decode($f['data'], true) ?: []; $ch = false;
      if (!empty($r['area']) && area_ok((string)$r['area']) && !in_array($r['area'], $fd['areas'] ?? [], true)) { $fd['areas'][] = $r['area']; $ch = true; }
      if (!empty($r['contact'])) { $cn = cut(trim((string)$r['contact']), 80); if (!array_filter($fd['contacts'] ?? [], function ($c) use ($cn) { return mb_strtolower($c['name'] ?? '') === mb_strtolower($cn); })) { $fd['contacts'][] = ['name' => $cn, 'role' => cut((string)($r['contactRole'] ?? 'Praxisanleiter:in'), 60), 'email' => cut((string)($r['contactEmail'] ?? ''), 120), 'phone' => cut((string)($r['contactPhone'] ?? ''), 40)]; $ch = true; } }
      if ($ch) q('UPDATE records SET data = ?, updated = ? WHERE id = ?', [json_encode($fd, JSON_UNESCAPED_UNICODE), now_iso(), $f['id']]);
      if ($type === 'einsaetze') {
        $st = $student($r['student'] ?? ''); if (!$st) { $err($n, 'Schüler*in nicht gefunden'); continue; }
        $from = $dt($r['from'] ?? ''); $to = $dt($r['to'] ?? ''); if ($from === '' || $to === '' || $to < $from) { $err($n, 'Zeitraum ungültig'); continue; }
        $area = (string)($r['area'] ?? ''); if (!area_ok($area)) { $err($n, 'Fachgebiet nicht erkannt'); continue; }
        if (q1("SELECT 1 FROM records WHERE kind = 'placement' AND owner = ? AND json_extract(data, '$.from') = ? AND json_extract(data, '$.facilityId') = ?", [$st['id'], $from, $f['id']])) { $res['skipped']++; continue; }
        $pd = ['studentId' => $st['id'], 'facilityId' => $f['id'], 'area' => $area, 'from' => $from, 'to' => $to, 'status' => 'bestätigt', 'note' => cut((string)($r['note'] ?? ''), 300)];
        q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'placement', ?, ?, ?, ?, ?)", [nid(), $st['id'], json_encode($pd, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]); $res['created']++;
      }
    } elseif ($type === 'bewerber') {
      $name = cut(trim((string)($r['name'] ?? '')), 120); if ($name === '') { $err($n, 'Name fehlt'); continue; }
      if (q1("SELECT 1 FROM records WHERE kind = 'applicant' AND lower(json_extract(data, '$.name')) = lower(?)", [$name])) { $res['skipped']++; continue; }
      $ad = rec_clean('applicant', ['name' => $name, 'email' => $r['email'] ?? '', 'phone' => $r['phone'] ?? '', 'birthdate' => $dt($r['birthdate'] ?? ''), 'address' => $r['address'] ?? '', 'status' => in_array($r['status'] ?? '', ['neu', 'in Prüfung', 'Gespräch', 'Zusage', 'Absage'], true) ? $r['status'] : 'neu', 'source' => $r['source'] ?? 'Datenübernahme', 'notes' => $r['notes'] ?? '', 'teamId' => '', 'rating' => 0, 'interview' => '', 'studentId' => '']);
      q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'applicant', NULL, ?, ?, ?, ?)", [nid(), json_encode($ad, JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]); $res['created']++;
    } elseif ($type === 'stundenplan') {
      $date = $dt($r['date'] ?? ''); $slot = (int)($r['slot'] ?? -1); $subj = cut(trim((string)($r['subject'] ?? '')), 80);
      if ($date === '' || $slot < 0 || $slot >= count(slots()) || $subj === '') { $err($n, 'Datum, Stunde oder Fach ungültig'); continue; }
      $wd = (int)date('N', strtotime($date)) - 1; if ($wd > 4) { $err($n, 'Wochenende'); continue; }
      $tid = $course($r['course'] ?? ''); if (!$tid) { $err($n, 'Kurs fehlt'); continue; }
      $te = $teacher($r['teacher'] ?? ''); $week = date('o', strtotime($date)) . '-W' . date('W', strtotime($date));
      if (q1('SELECT 1 FROM timetable WHERE team_id = ? AND week = ? AND day = ? AND slot = ?', [$tid, $week, $wd, $slot])) { $res['skipped']++; continue; }
      q('INSERT INTO timetable (id, team_id, day, slot, subject, teacher_id, room, note, week, status, color) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [nid(), $tid, $wd, $slot, $subj, $te ? $te['id'] : null, cut((string)($r['room'] ?? ''), 40), cut((string)($r['note'] ?? ''), 120), $week, '', '']);
      $res['created']++;
      if (!$te && !empty($r['teacher']) && count($res['errors']) < 200) $res['errors'][] = ['row' => $n, 'msg' => 'Lehrkraft „' . cut((string)$r['teacher'], 60) . '“ nicht gefunden – Stunde ohne Lehrkraft angelegt'];
    } elseif ($type === 'praxisanleitungen') {
      $st = $student($r['student'] ?? ''); if (!$st) { $err($n, 'Schüler*in nicht gefunden'); continue; }
      $date = $dt($r['date'] ?? ''); if ($date === '') { $err($n, 'Datum ungültig'); continue; }
      $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string)($r['time'] ?? ''))) ? trim((string)$r['time']) : '';
      $title = cut(trim((string)($r['title'] ?? '')), 120) ?: 'Praxisanleitung'; $h = (float)str_replace(',', '.', (string)($r['hours'] ?? '1')); if ($h <= 0 || $h > 24) $h = 1;
      $area = cut(trim((string)($r['area'] ?? '')), 20); $instr = cut(trim((string)($r['instructor'] ?? '')), 80);
      if (q1("SELECT 1 FROM records WHERE kind = 'paplan' AND owner = ? AND json_extract(data, '$.date') = ? AND json_extract(data, '$.time') = ? AND json_extract(data, '$.title') = ?", [$st['id'], $date, $time, $title])) { $res['skipped']++; continue; }
      q("INSERT INTO records (id, kind, owner, data, created, updated, by_id) VALUES (?, 'paplan', ?, ?, ?, ?, ?)", [nid(), $st['id'], json_encode(['studentId' => $st['id'], 'date' => $date, 'time' => $time, 'hours' => round($h, 2), 'title' => $title, 'instructor' => $instr, 'area' => $area, 'status' => 'geplant', 'note' => cut((string)($r['note'] ?? ''), 300)], JSON_UNESCAPED_UNICODE), now_iso(), now_iso(), $u['id']]);
      $res['created']++;
    } elseif ($type === 'termine') {
      $date = $dt($r['date'] ?? ''); $title = cut(trim((string)($r['title'] ?? '')), 120); if ($date === '' || $title === '') { $err($n, 'Datum oder Titel fehlt'); continue; }
      $scope = ($r['scope'] ?? '') === 'all' && can($u, 'teams_post') ? 'all' : 'private'; $to = $dt($r['dateTo'] ?? ''); if ($to !== '' && $to < $date) $to = '';
      $tm = function ($x) { $x = trim((string)$x); return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $x) ? $x : ''; };
      $etype = in_array($r['type'] ?? '', EVENT_TYPES, true) ? $r['type'] : ($scope === 'private' ? 'Meeting / Besprechung' : 'Veranstaltung');
      if (q1('SELECT 1 FROM events WHERE created_by = ? AND date = ? AND title = ? AND start = ?', [$u['id'], $date, $title, $tm($r['start'] ?? '')])) { $res['skipped']++; continue; }
      q('INSERT INTO events (id, team_id, scope, title, type, date, date_to, start, end_t, location, note, busy, created_by, created) VALUES (?,NULL,?,?,?,?,?,?,?,?,?,?,?,?)', [nid(), $scope, $title, $etype, $date, $to ?: null, $tm($r['start'] ?? ''), $tm($r['end'] ?? ''), cut((string)($r['location'] ?? ''), 80), cut((string)($r['note'] ?? ''), 1000), $u['role'] !== 'schueler' && !empty($r['busy']) ? 1 : 0, $u['id'], now_iso()]);
      $res['created']++;
    }
    } catch (Throwable $e) { $err($n, 'Fehler beim Speichern'); }
  }
  db()->commit();
  out($res);
}
case 'grade_types_save': {
  need('grades_edit');
  $kind = s($in, 'kind', 10); if (!in_array($kind, ['noten', 'praxis'], true)) fail('Ungültiger Bereich.');
  $l = array_values(array_unique(array_filter(array_map(function ($x) { return cut(trim((string)$x), 60); }, is_array($in['types'] ?? null) ? $in['types'] : []), 'strlen')));
  if (count($l) > 40) fail('Höchstens 40 Arten.');
  $gt = get_setting('grade_types', []); if (!is_array($gt)) $gt = []; if ($l) $gt[$kind] = $l; else unset($gt[$kind]); set_setting('grade_types', (object)$gt); out();
}
case 'grading_save': {
  need('reports_edit'); $in2 = is_array($in['grading'] ?? null) ? $in['grading'] : [];
  $tw = []; foreach ((is_array($in2['typeWeights'] ?? null) ? $in2['typeWeights'] : []) as $k => $v) { $k = cut((string)$k, 60); $v = (float)$v; if ($k !== '' && $v >= 0 && $v <= 20) $tw[$k] = $v; }
  $g = ['mode' => in_array($in2['mode'] ?? '', ['noten', 'fach', 'ks'], true) ? $in2['mode'] : 'noten', 'decimals' => in_array((int)($in2['decimals'] ?? 2), [1, 2], true) ? (int)$in2['decimals'] : 2,
    'round' => ($in2['round'] ?? '') === 'abschneiden' ? 'abschneiden' : 'runden', 'pass' => max(1, min(6, (float)($in2['pass'] ?? 4))), 'typeWeights' => $tw ?: (object)[], 'warnPct' => max(10, min(100, (int)($in2['warnPct'] ?? 75)))];
  set_setting('grading', $g); out();
}
case 'slots_save': {
  need('timetable_edit');
  $in_slots = $in['slots'] ?? null;
  if (!is_array($in_slots) || count($in_slots) < 1 || count($in_slots) > 14) fail('Bitte 1 bis 14 Unterrichtsstunden angeben.');
  $out = []; $prev = '00:00';
  foreach (array_values($in_slots) as $i => $sl) {
    $a = is_array($sl) ? (string)($sl[0] ?? '') : ''; $b = is_array($sl) ? (string)($sl[1] ?? '') : '';
    $re = '/^([01]\d|2[0-3]):[0-5]\d$/';
    if (!preg_match($re, $a) || !preg_match($re, $b)) fail(($i + 1) . '. Stunde: Bitte Uhrzeiten im Format HH:MM angeben.');
    if ($b <= $a) fail(($i + 1) . '. Stunde: Das Ende muss nach dem Beginn liegen.');
    if ($a < $prev) fail(($i + 1) . '. Stunde beginnt, bevor die vorherige Stunde endet.');
    $out[] = [$a, $b]; $prev = $b;
  }
  $used = q1('SELECT MAX(slot) m FROM timetable');
  if ($used && $used['m'] !== null && (int)$used['m'] >= count($out)) fail('In der ' . ((int)$used['m'] + 1) . '. Stunde sind noch Unterrichtsstunden eingetragen. Bitte diese zuerst löschen oder verschieben.');
  set_setting('slots', $out);
  out();
}
case 'abs_rules_save': {
  need('absences_edit');
  $scope = s($in, 'scope', 32, 'Geltungsbereich');
  $cur = get_setting('absence_rules', []);
  if ($scope === 'default') $cur['default'] = valid_rule($in['rule'] ?? null);
  else {
    team_or_fail($scope);
    $teams = $cur['teams'] ?? [];
    if (($in['rule'] ?? null) === null) unset($teams[$scope]); else $teams[$scope] = valid_rule($in['rule']);
    $cur['teams'] = $teams;
  }
  set_setting('absence_rules', $cur);
  out();
}
case 'tt_copy': {
  need('timetable_edit');
  $team = team_or_fail(s($in, 'teamId', 32, 'Kurs'));
  $from = wk($in, 'from');
  $targets = array_values(array_unique(array_filter(array_map('strval', is_array($in['to'] ?? null) ? $in['to'] : []), 'week_ok')));
  $targets = array_values(array_filter($targets, function ($w) use ($from) { return $w !== $from; }));
  if (!$targets) fail('Bitte mindestens eine Zielwoche wählen.');
  if (count($targets) > 52) fail('Höchstens 52 Wochen auf einmal.');
  $src = qa('SELECT * FROM timetable WHERE team_id = ? AND week = ?', [$team['id'], $from]);
  if (!$src) fail('Die Quellwoche ist leer.');
  $replace = !empty($in['replace']); $n = 0; $skipped = 0;
  db()->beginTransaction();
  foreach ($targets as $w) {
    if ($replace) q('DELETE FROM timetable WHERE team_id = ? AND week = ?', [$team['id'], $w]);
    foreach ($src as $r) {
      if (!$replace && q1('SELECT 1 FROM timetable WHERE team_id = ? AND week = ? AND day = ? AND slot = ?', [$team['id'], $w, $r['day'], $r['slot']])) { $skipped++; continue; }
      q('INSERT INTO timetable (id, team_id, day, slot, subject, teacher_id, room, note, week, color, unit_id, ext_teacher, status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [nid(), $team['id'], $r['day'], $r['slot'], $r['subject'], $r['teacher_id'], $r['room'], '', $w, $r['color'], $r['unit_id'], $r['ext_teacher'] ?? '', $r['status'] === 'lernfrei' ? 'lernfrei' : '']);
      $n++;
    }
  }
  db()->commit();
  out(['copied' => $n, 'skipped' => $skipped]);
}
case 'tt_clear': {
  need('timetable_edit');
  $team = team_or_fail(s($in, 'teamId', 32, 'Kurs'));
  q('DELETE FROM timetable WHERE team_id = ? AND week = ?', [$team['id'], wk($in)]);
  out();
}
case 'tt_delete': { need('timetable_edit'); q('DELETE FROM timetable WHERE id = ?', [s($in, 'id', 32)]); out(); }

/* ===== Noten & Praxisnoten ===== */
case 'grade_save': {
  $u = need_own('grades_edit', s($in, 'studentId', 32));
  $kind = s($in, 'kind', 10) === 'praxis' ? 'praxis' : 'noten';
  $id = s($in, 'id', 32);
  $st = student_or_fail(s($in, 'studentId', 32));
  if ($id !== '' && !can($u, 'grades_edit') && !q1('SELECT 1 FROM grades WHERE id = ? AND student_id = ?', [$id, $u['id']])) fail('Eintrag nicht gefunden.', 404);
  $key = s($in, 'key', 80, $kind === 'praxis' ? 'Einsatzbereich' : 'Fach');
  $val = is_numeric($in['value'] ?? null) ? round((float)$in['value'], 1) : 0;
  if ($val < 1 || $val > 6) fail('Die Note muss zwischen 1,0 und 6,0 liegen.');
  $w = (float)($in['weight'] ?? 1); if (!in_array($w, [0.5, 1.0, 2.0, 3.0], true)) $w = 1.0;
  $ks = $kind === 'noten' ? (int)($in['ks'] ?? 0) : 0; if ($ks < 0 || $ks > 30) fail('Ungültiger Kompetenzschwerpunkt.');
  $vals = [$kind, $st['id'], $key, s($in, 'type', 60, 'Art'), $val, $w, d($in, 'date', 'Datum'), s($in, 'comment', 500), $kind === 'praxis' ? s($in, 'assessor', 80) : '', $u['id'], now_iso(), $ks];
  if ($id !== '') {
    if (!q1('SELECT 1 FROM grades WHERE id = ?', [$id])) fail('Eintrag nicht gefunden.', 404);
    q('UPDATE grades SET kind=?, student_id=?, gkey=?, type=?, value=?, weight=?, date=?, comment=?, assessor=?, by_id=?, updated=?, ks=? WHERE id = ?', array_merge($vals, [$id])); es_detach('grades', $id);
  } else q('INSERT INTO grades (kind, student_id, gkey, type, value, weight, date, comment, assessor, by_id, updated, ks, id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [nid()]));
  out();
}
case 'grade_delete': { $g = q1('SELECT * FROM grades WHERE id = ?', [s($in, 'id', 32)]); if (!$g) fail('Eintrag nicht gefunden.', 404); need_own('grades_edit', $g['student_id']); es_tomb_add($g['student_id'], $g['ext_id'] ?? null); q('DELETE FROM grades WHERE id = ?', [$g['id']]); out(); }

/* ===== Fehlzeiten ===== */
case 'abs_save': {
  $u = need_own('absences_edit', s($in, 'studentId', 32));
  $id = s($in, 'id', 32);
  $st = student_or_fail(s($in, 'studentId', 32));
  if ($id !== '' && !can($u, 'absences_edit') && !q1('SELECT 1 FROM absences WHERE id = ? AND student_id = ?', [$id, $u['id']])) fail('Eintrag nicht gefunden.', 404);
  $from = d($in, 'from', '„Von“'); $to = d($in, 'to', '„Bis“');
  if ($to < $from) fail('„Bis“ darf nicht vor „Von“ liegen.');
  $type = s($in, 'type', 40); if (!in_array($type, ABS_TYPES, true)) fail('Ungültige Art.');
  $area = s($in, 'area', 20) === 'Praxis' ? 'Praxis' : 'Theorie';
  $vals = [$st['id'], $from, $to, $type, $area, s($in, 'note', 300), $u['id'], now_iso(), abs_hours($in, $from, $to, true)];
  if ($id !== '') {
    if (!q1('SELECT 1 FROM absences WHERE id = ?', [$id])) fail('Eintrag nicht gefunden.', 404);
    q("UPDATE absences SET student_id=?, from_d=?, to_d=?, type=?, area=?, note=?, by_id=?, updated=?, hours=?, status='confirmed' WHERE id = ?", array_merge($vals, [$id])); es_detach('absences', $id);
  } else q('INSERT INTO absences (student_id, from_d, to_d, type, area, note, by_id, updated, hours, id) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [nid()]));
  out();
}
case 'sick_report': {
  $u = need_login();
  if ($u['role'] !== 'schueler') fail('Krankmeldungen über das Portal sind nur für Schüler*innen.', 403);
  $from = d($in, 'from', '„Von“'); $to = d($in, 'to', '„Bis“');
  if ($to < $from) fail('„Bis“ darf nicht vor „Von“ liegen.');
  if ((strtotime($to) - strtotime($from)) / 86400 > 60) fail('Bitte höchstens 60 Tage auf einmal melden.');
  if (strtotime($from) < strtotime('-60 days')) fail('Krankmeldungen können höchstens 60 Tage rückwirkend abgegeben werden.');
  $area = s($in, 'area', 20) === 'Praxis' ? 'Praxis' : 'Theorie';
  $overlap = q1("SELECT 1 FROM absences WHERE student_id = ? AND status <> 'rejected' AND from_d <= ? AND to_d >= ?", [$u['id'], $to, $from]);
  if ($overlap) fail('Für diesen Zeitraum ist bereits eine Fehlzeit oder Krankmeldung eingetragen.');
  q("INSERT INTO absences (id, student_id, from_d, to_d, type, area, note, by_id, updated, status, reported_at, hours) VALUES (?,?,?,?,'Krank',?,?,?,?,'pending',?,?)",
    [nid(), $u['id'], $from, $to, $area, s($in, 'note', 300), $u['id'], now_iso(), now_iso(), abs_hours($in, $from, $to, false)]);
  out();
}
case 'sick_withdraw': {
  $u = need_login();
  $a = q1('SELECT * FROM absences WHERE id = ?', [s($in, 'id', 32)]);
  if (!$a || $a['student_id'] !== $u['id']) fail('Krankmeldung nicht gefunden.', 404);
  if ($a['status'] !== 'pending') fail('Nur noch nicht bestätigte Krankmeldungen können zurückgezogen werden.');
  q('DELETE FROM absences WHERE id = ?', [$a['id']]);
  out();
}
case 'abs_decide': {
  $u = need('absences_edit');
  $a = q1('SELECT * FROM absences WHERE id = ?', [s($in, 'id', 32)]);
  if (!$a) fail('Krankmeldung nicht gefunden.', 404);
  if ($a['status'] !== 'pending') fail('Diese Krankmeldung wurde bereits bearbeitet.');
  $note = s($in, 'note', 300);
  if (!empty($in['approve'])) {
    $type = s($in, 'type', 40); if (!in_array($type, ABS_TYPES, true)) $type = 'Krank';
    $h = (isset($in['hours']) && $in['hours'] !== '') ? abs_hours($in, $a['from_d'], $a['to_d'], true) : (float)$a['hours'];
    q("UPDATE absences SET status = 'confirmed', type = ?, decided_by = ?, decided_at = ?, decision_note = ?, updated = ?, hours = ? WHERE id = ?", [$type, $u['id'], now_iso(), $note, now_iso(), $h, $a['id']]);
  } else {
    q("UPDATE absences SET status = 'rejected', decided_by = ?, decided_at = ?, decision_note = ?, updated = ? WHERE id = ?", [$u['id'], now_iso(), $note, now_iso(), $a['id']]);
  }
  out();
}
case 'abs_delete': { $a = q1('SELECT * FROM absences WHERE id = ?', [s($in, 'id', 32)]); if (!$a) fail('Eintrag nicht gefunden.', 404); need_own('absences_edit', $a['student_id']); es_tomb_add($a['student_id'], $a['ext_id'] ?? null); q('DELETE FROM absences WHERE id = ?', [$a['id']]); out(); }

/* ===== Teams ===== */
case 'team_save': {
  $u = need_login();
  $id = s($in, 'id', 32);
  $name = s($in, 'name', 60, 'Name des Teams');
  $desc = s($in, 'description', 160);
  $members = array_values(array_unique(array_filter(array_map('strval', is_array($in['members'] ?? null) ? $in['members'] : []))));
  $members = $members ? qcol('SELECT id FROM users WHERE id IN (' . inq($members) . ')', $members) : [];
  $parent = null;
  if ($id !== '') { $t = team_or_fail($id); if ($t['parent_id']) $parent = team_or_fail($t['parent_id']); }
  else if (s($in, 'parentId', 32) !== '') {
    $parent = team_or_fail(s($in, 'parentId', 32));
    if ($parent['parent_id']) fail('Unterteams können keine weiteren Unterteams haben.');
  }
  $parentMembers = $parent ? qcol('SELECT user_id FROM team_members WHERE team_id = ?', [$parent['id']]) : null;
  if (!is_super($u) && !in_array($u['id'], $members, true) && ($parentMembers === null || in_array($u['id'], $parentMembers, true))) $members[] = $u['id'];
  if ($parentMembers !== null) $members = array_values(array_intersect($members, $parentMembers)); // Unterteam: nur Mitglieder des Hauptteams
  db()->beginTransaction();
  if ($id !== '') {
    if (!can_manage_team($u, $t)) fail('Dafür fehlt dir die Berechtigung.', 403);
    q('UPDATE teams SET name = ?, description = ? WHERE id = ?', [$name, $desc, $id]);
    q('DELETE FROM team_members WHERE team_id = ?', [$id]);
  } else {
    if ($parent) { if (!can_manage_team($u, $parent) && !(pm() && is_member($parent['id'], $u['id']))) fail('Nur wer das Hauptteam verwaltet, kann Unterteams erstellen.', 403); }
    else if (!can($u, 'teams_create')) fail('Dafür fehlt dir die Berechtigung.', 403);
    $id = nid();
    q('INSERT INTO teams (id, name, description, owner, created, parent_id) VALUES (?,?,?,?,?,?)', [$id, $name, $desc, $u['id'], now_iso(), $parent ? $parent['id'] : null]);
  }
  foreach ($members as $m) q('INSERT INTO team_members (team_id, user_id) VALUES (?,?)', [$id, $m]);
  if (!$parent && array_key_exists('start', $in)) { $st = s($in, 'start', 10); if ($st !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $st)) fail('Ungültiger Ausbildungsbeginn.'); $tm = get_setting('team_meta', []); if (!is_array($tm)) $tm = []; if ($st === '') unset($tm[$id]['start']); else $tm[$id]['start'] = $st; set_setting('team_meta', (object)$tm); }
  if (!$parent && array_key_exists('program', $in)) { $pk = s($in, 'program', 12); $tp = team_programs(); if ($pk !== '' && program_exists($pk)) $tp[$id] = $pk; else unset($tp[$id]); set_setting('team_programs', (object)$tp); }
  if (!$parent) { // Wer aus dem Hauptteam entfernt wird, verlässt auch dessen Unterteams
    $subs = sub_team_ids($id);
    if ($subs) q('DELETE FROM team_members WHERE team_id IN (' . inq($subs) . ') AND user_id NOT IN (' . inq($members) . ')', array_merge($subs, $members));
  }
  db()->commit();
  out(['id' => $id]);
}
case 'team_delete': {
  $u = need_login();
  $t = team_or_fail(s($in, 'id', 32));
  if (!can_manage_team($u, $t)) fail('Dafür fehlt dir die Berechtigung.', 403);
  $ids = array_merge([$t['id']], sub_team_ids($t['id']));
  foreach (qcol('SELECT stored FROM files WHERE team_id IN (' . inq($ids) . ')', $ids) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  foreach (sub_files_for('a.team_id IN (' . inq($ids) . ')', $ids) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  foreach (qcol('SELECT avatar FROM teams WHERE avatar IS NOT NULL AND id IN (' . inq($ids) . ')', $ids) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  q('DELETE FROM teams WHERE id IN (' . inq($ids) . ')', $ids);
  out();
}
case 'post_create': {
  $u = need_login();
  $t = need_team_access($u, s($in, 'teamId', 32));
  if (!can($u, 'teams_post') && !is_space($t)) fail('Dafür fehlt dir die Berechtigung.', 403);   // in eigenen Spaces dürfen alle Mitglieder posten
  $poll = null;
  if (is_array($in['poll'] ?? null)) {
    $opts = array_values(array_filter(array_map(function ($o) { return cut(trim((string)$o), 120); }, is_array($in['poll']['options'] ?? null) ? $in['poll']['options'] : []), 'strlen'));
    if (count($opts) < 2) fail('Eine Umfrage braucht mindestens zwei Antworten.');
    if (count($opts) > 12) fail('Höchstens 12 Antworten pro Umfrage.');
    $poll = json_encode(['options' => $opts, 'multi' => !empty($in['poll']['multi'])], JSON_UNESCAPED_UNICODE);
  }
  q('INSERT INTO posts (id, team_id, author_id, title, body, date, pinned, need_ack, poll) VALUES (?,?,?,?,?,?,?,?,?)',
    [nid(), $t['id'], $u['id'], s($in, 'title', 120, 'Titel'), s($in, 'body', 5000, 'Text'), now_iso(), !empty($in['pinned']) ? 1 : 0, !empty($in['needAck']) ? 1 : 0, $poll]);
  out();
}
case 'post_delete': {
  $u = need_login();
  $p = q1('SELECT * FROM posts WHERE id = ?', [s($in, 'id', 32)]);
  if (!$p) fail('Info nicht gefunden.', 404);
  if ($p['author_id'] !== $u['id'] && !is_super($u) && !can_manage_team($u, team_or_fail($p['team_id']))) fail('Dafür fehlt dir die Berechtigung.', 403);
  q('DELETE FROM posts WHERE id = ?', [$p['id']]);
  out();
}
case 'post_pin': {
  $u = need_login();
  $p = q1('SELECT * FROM posts WHERE id = ?', [s($in, 'id', 32)]); if (!$p) fail('Info nicht gefunden.', 404);
  $t = need_team_access($u, $p['team_id']);
  if ($p['author_id'] !== $u['id'] && !can_manage_team($u, $t)) fail('Dafür fehlt dir die Berechtigung.', 403);
  q('UPDATE posts SET pinned = ? WHERE id = ?', [!empty($in['pinned']) ? 1 : 0, $p['id']]);
  out();
}
case 'post_ack': {
  $u = need_login();
  $p = q1('SELECT * FROM posts WHERE id = ?', [s($in, 'id', 32)]); if (!$p) fail('Info nicht gefunden.', 404);
  need_team_access($u, $p['team_id']);
  q('INSERT OR IGNORE INTO post_acks (post_id, user_id, at) VALUES (?,?,?)', [$p['id'], $u['id'], now_iso()]);
  out();
}
case 'poll_vote': {
  $u = need_login();
  $p = q1('SELECT * FROM posts WHERE id = ?', [s($in, 'id', 32)]); if (!$p || !$p['poll']) fail('Umfrage nicht gefunden.', 404);
  need_team_access($u, $p['team_id']);
  $poll = json_decode($p['poll'], true);
  $ch = array_values(array_unique(array_filter(array_map('intval', is_array($in['choices'] ?? null) ? $in['choices'] : []), function ($i) use ($poll) { return $i >= 0 && $i < count($poll['options']); })));
  if (!$ch) { q('DELETE FROM poll_votes WHERE post_id = ? AND user_id = ?', [$p['id'], $u['id']]); out(); }
  if (empty($poll['multi']) && count($ch) > 1) $ch = [$ch[0]];
  q('INSERT OR REPLACE INTO poll_votes (post_id, user_id, choices, at) VALUES (?,?,?,?)', [$p['id'], $u['id'], json_encode($ch), now_iso()]);
  out();
}
case 'profile_save': {
  $u = need_login(); $p = json_decode((string)($u['profile'] ?? '{}'), true) ?: [];
  if (array_key_exists('phone', $in)) { $ph = trim(s($in, 'phone', 40)); if ($ph !== '' && !preg_match('/^[+0-9 ()\/.\-]{4,40}$/', $ph)) fail('Bitte eine gültige Telefonnummer eingeben (Ziffern, Leerzeichen, + - / ( )).'); $p['phone'] = $ph; }
  if (array_key_exists('status', $in)) { $st = s($in, 'status', 20); if (!in_array($st, STATUS_OPTS, true)) fail('Ungültiger Status.'); $p['status'] = $st; $p['statusText'] = trim(s($in, 'statusText', 80)); $p['statusAt'] = now_iso(); }
  if (isset($in['share']) && is_array($in['share'])) { $sh = []; foreach (SHARE_KEYS as $k => $d) $sh[$k] = array_key_exists($k, $in['share']) ? (bool)$in['share'][$k] : (bool)(($p['share'][$k] ?? $d)); $p['share'] = $sh; }
  q('UPDATE users SET profile = ? WHERE id = ?', [json_encode($p, JSON_UNESCAPED_UNICODE), $u['id']]);
  out(['profile' => profile_of(q1('SELECT * FROM users WHERE id = ?', [$u['id']]))]);
}
case 'dash_save': {
  $u = need_login(); $cur = json_decode((string)($u['prefs'] ?? '{}'), true) ?: [];
  if (!empty($in['reset'])) unset($cur['dash']);
  else {
    $tiles = []; $seen = [];
    foreach (array_slice(is_array($in['tiles'] ?? null) ? $in['tiles'] : [], 0, 40) as $t) {
      $id = is_array($t) ? (string)($t['id'] ?? '') : ''; $sz = is_array($t) ? (string)($t['s'] ?? 'M') : 'M';
      if (!in_array($id, DASH_TILES, true) || isset($seen[$id])) continue; $seen[$id] = 1;
      $tiles[] = ['id' => $id, 's' => in_array($sz, ['S', 'M', 'L'], true) ? $sz : 'M'];
    }
    $cur['dash'] = $tiles;
  }
  q('UPDATE users SET prefs = ? WHERE id = ?', [json_encode($cur ?: (object)[], JSON_UNESCAPED_UNICODE), $u['id']]); out(['dash' => $cur['dash'] ?? null]);
}
case 'my_employer_save': {
  $u = need_login();
  if ($u['role'] === 'schueler' && !pm()) fail('Das Anstellungs-Krankenhaus legt die Schule fest.', 403);
  $m = json_decode((string)($u['folder_meta'] ?? '{}'), true) ?: [];
  $e = s($in, 'employer', 32);
  if ($e === '') unset($m['employer']); else { if (!q1("SELECT 1 FROM records WHERE kind = 'facility' AND id = ?", [$e])) fail('Bitte eine Einrichtung aus der Liste wählen.'); $m['employer'] = $e; }
  q('UPDATE users SET folder_meta = ? WHERE id = ?', [json_encode($m ?: (object)[], JSON_UNESCAPED_UNICODE), $u['id']]); out();
}
case 'look_save': {
  $u = need_login(); $t = s($in, 'theme', 10); $a = s($in, 'accent', 20);
  if (!in_array($t, ['light', 'dark', 'ultra'], true)) fail('Ungültiger Farbmodus.');
  if (!preg_match('/^(#[0-9a-fA-F]{6}|[a-z]{2,20})$/', $a)) fail('Ungültige Akzentfarbe.');
  $cur = json_decode((string)($u['prefs'] ?? '{}'), true) ?: []; $cur['theme'] = $t; $cur['accent'] = strtolower($a);
  q('UPDATE users SET prefs = ? WHERE id = ?', [json_encode($cur, JSON_UNESCAPED_UNICODE), $u['id']]); out();
}
case 'prefs_save': {
  $u = need_login();
  $color = s($in, 'color', 7); if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) fail('Ungültige Farbe.');
  $subjects = array_values(array_unique(array_filter(array_map(function ($x) { return cut(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$x) ?? ''), 80); }, is_array($in['subjects'] ?? null) ? $in['subjects'] : []), 'strlen')));
  if (count($subjects) > 40) fail('Höchstens 40 Standard-Fächer.');
  $cur = json_decode((string)($u['prefs'] ?? '{}'), true) ?: [];
  $cur['color'] = $color; $cur['subjects'] = $subjects;
  q('UPDATE users SET prefs = ? WHERE id = ?', [json_encode($cur, JSON_UNESCAPED_UNICODE), $u['id']]);
  out();
}
case 'event_save': {
  $u = need_login();
  $id = s($in, 'id', 32);
  $scope = s($in, 'scope', 10); if (!in_array($scope, ['team', 'all', 'private'], true)) $scope = 'team';
  if ($u['role'] === 'schueler') $scope = 'private'; // Schüler*innen: nur eigene Termine
  $teamId = null;
  if ($scope === 'team') { if (!can($u, 'teams_post')) fail('Dafür fehlt dir die Berechtigung.', 403); $teamId = need_team_access($u, s($in, 'teamId', 32, 'Team'))['id']; }
  if ($scope === 'all' && !can($u, 'teams_post')) fail('Dafür fehlt dir die Berechtigung.', 403);
  $type = s($in, 'type', 30); if (!in_array($type, EVENT_TYPES, true)) $type = 'Sonstiges';
  $date = d($in, 'date', 'Datum'); $to = s($in, 'dateTo', 10) !== '' ? d($in, 'dateTo', '„Bis“') : '';
  if ($to !== '' && $to < $date) fail('„Bis“ darf nicht vor dem Datum liegen.');
  $st = hhmm($in, 'start'); $en = hhmm($in, 'end'); if ($st !== '' && $en !== '' && $en <= $st && ($to === '' || $to === $date)) fail('Das Ende muss nach dem Beginn liegen.');
  $busy = $u['role'] !== 'schueler' && !empty($in['busy']) ? 1 : 0;
  $vals = [$teamId, $scope, s($in, 'title', 120, 'Titel'), $type, $date, $to ?: null, $st, $en, s($in, 'location', 80), s($in, 'note', 1000), $busy];
  if ($id !== '') {
    $e = q1('SELECT * FROM events WHERE id = ?', [$id]); if (!$e) fail('Termin nicht gefunden.', 404);
    if (!event_can_edit($u, $e)) fail('Dafür fehlt dir die Berechtigung.', 403);
    if (($e['source'] ?? '') === 'ms') fail('Dieser Termin stammt aus Outlook – bitte dort ändern. Änderungen werden beim nächsten Abgleich übernommen.');
    if ($e['created_by'] !== $u['id']) $vals[10] = (int)$e['busy'];
    q('UPDATE events SET team_id=?, scope=?, title=?, type=?, date=?, date_to=?, start=?, end_t=?, location=?, note=?, busy=? WHERE id = ?', array_merge($vals, [$id]));
  } else { $id = nid(); q('INSERT INTO events (team_id, scope, title, type, date, date_to, start, end_t, location, note, busy, id, created_by, created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$id, $u['id'], now_iso()])); }
  $msr = []; $ev = q1('SELECT source, ext_id FROM events WHERE id = ?', [$id]);
  if ((!empty($in['outlook']) || !empty($in['teamsMeeting']) || ($ev['source'] === 'push' && $ev['ext_id'])) && (ms_feature('calendar') || ms_feature('teams')) && q1('SELECT 1 FROM ms_links WHERE user_id = ?', [$u['id']])) {
    try { $msr = ms_push_event($u, $id, !empty($in['teamsMeeting']) && ms_feature('teams')); } catch (RuntimeException $x) { $msr = ['error' => $x->getMessage()]; }
  }
  out(['id' => $id, 'ms' => (object)$msr]);
}
case 'event_delete': {
  $u = need_login();
  $e = q1('SELECT * FROM events WHERE id = ?', [s($in, 'id', 32)]); if (!$e) fail('Termin nicht gefunden.', 404);
  if (!event_can_edit($u, $e)) fail('Dafür fehlt dir die Berechtigung.', 403);
  if (($e['source'] ?? '') === 'ms') fail('Dieser Termin stammt aus Outlook – bitte dort löschen.');
  if (($e['source'] ?? '') === 'push' && $e['ext_id'] && !empty($in['outlookToo'])) { try { graph($u['id'], 'DELETE', '/me/events/' . rawurlencode($e['ext_id'])); } catch (RuntimeException $x) { } }
  q('DELETE FROM events WHERE id = ?', [$e['id']]);
  out();
}
case 'chat_seen': {
  $u = need_login();
  $t = need_team_access($u, s($in, 'teamId', 32));
  q('INSERT OR REPLACE INTO chat_seen (user_id, team_id, at) VALUES (?,?,?)', [$u['id'], $t['id'], now_iso()]);
  out();
}
case 'visits_bulk': {
  $u = need('visits_edit');
  $teacher = s($in, 'teacherId', 32); $comp = s($in, 'companion', 100);
  if ($teacher !== '' && !q1("SELECT 1 FROM users WHERE id = ? AND role IN ('lehrer','admin','developer')", [$teacher])) fail('Ungültige Lehrkraft.');
  $area = s($in, 'area', 80); $note = s($in, 'note', 500);
  $rows = is_array($in['rows'] ?? null) ? $in['rows'] : [];
  if (!$rows) fail('Bitte mindestens eine*n Schüler*in mit Datum angeben.');
  if (count($rows) > 300) fail('Zu viele Einträge auf einmal.');
  db()->beginTransaction(); $n = 0;
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $st = student_or_fail(s($r, 'studentId', 32));
    q('INSERT INTO visits (id, student_id, date, time, location, area, teacher_id, note, status, created_by, created, companion) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
      [nid(), $st['id'], d($r, 'date', 'Datum (' . $st['name'] . ')'), hhmm($r, 'time'), s($r, 'location', 120), s($r, 'area', 80) ?: $area, $teacher ?: ($comp !== '' ? null : $u['id']), $note, 'geplant', $u['id'], now_iso(), $teacher ? '' : $comp]);
    $n++;
  }
  db()->commit();
  out(['saved' => $n]);
}
case 'visit_save': {
  $u = need_login(); $id = s($in, 'id', 32);
  if ($id === '') { $sid = s($in, 'studentId', 32) ?: $u['id']; need_own('visits_edit', $sid); student_or_fail($sid); $v = null; }
  else { $v = q1('SELECT * FROM visits WHERE id = ?', [$id]); if (!$v) fail('Praxisbegleitung nicht gefunden.', 404); need_own('visits_edit', $v['student_id']); }
  $teacher = s($in, 'teacherId', 32); $comp = s($in, 'companion', 100); if ($comp !== '') $teacher = '';
  if ($teacher !== '' && !q1("SELECT 1 FROM users WHERE id = ? AND role IN ('lehrer','admin','developer')", [$teacher])) fail('Ungültige Lehrkraft.');
  $status = s($in, 'status', 20); if (!in_array($status, VISIT_STATUS, true)) $status = 'geplant';
  $vals = [d($in, 'date', 'Datum'), hhmm($in, 'time'), s($in, 'location', 120), s($in, 'area', 80), $teacher ?: null, s($in, 'note', 500), $status, $comp];
  if ($v) q('UPDATE visits SET date = ?, time = ?, location = ?, area = ?, teacher_id = ?, note = ?, status = ?, companion = ? WHERE id = ?', array_merge($vals, [$v['id']]));
  else q('INSERT INTO visits (date, time, location, area, teacher_id, note, status, companion, id, student_id, created_by, created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [nid(), $sid, $u['id'], now_iso()]));
  out();
}
case 'visit_delete': { $v = q1('SELECT * FROM visits WHERE id = ?', [s($in, 'id', 32)]); if (!$v) fail('Praxisbegleitung nicht gefunden.', 404); need_own('visits_edit', $v['student_id']); q('DELETE FROM visits WHERE id = ?', [$v['id']]); out(); }
case 'visit_student_update': {
  $u = need_login();
  $v = q1('SELECT * FROM visits WHERE id = ?', [s($in, 'id', 32)]);
  if (!$v || $v['student_id'] !== $u['id']) fail('Praxisbegleitung nicht gefunden.', 404);
  if ($v['status'] !== 'geplant') fail('Diese Praxisbegleitung kann nicht mehr geändert werden.');
  q('UPDATE visits SET time = ?, location = ?, area = ? WHERE id = ?', [hhmm($in, 'time'), s($in, 'location', 120), s($in, 'area', 80), $v['id']]);
  out();
}
case 'hours_list': {
  $u = need_login(); $sid = folder_read($u, (string)($_GET['student'] ?? ''));
  out(['rows' => array_map('ph_row', qa('SELECT * FROM practice_hours WHERE student_id = ? ORDER BY date', [$sid])), 'pa' => array_map('pa_row', qa('SELECT * FROM practice_pa WHERE student_id = ? ORDER BY date', [$sid])), 'sigs' => array_map('sig_row', qa('SELECT * FROM signatures WHERE student_id = ? ORDER BY created DESC LIMIT 200', [$sid]))]);
}
case 'hours_add': {
  $u = need_login(); $sid = folder_write($u, s($in, 'studentId', 32));
  $vals = hours_vals($in);
  $dates = array_values(array_unique(array_filter(array_map('strval', is_array($in['dates'] ?? null) ? $in['dates'] : []))));
  if (!$dates) fail('Bitte mindestens ein Datum angeben.');
  if (count($dates) > 400) fail('Höchstens 400 Tage auf einmal.');
  db()->beginTransaction(); $n = 0; $skip = 0; $newIds = [];
  foreach ($dates as $dt) {
    $d = d(['x' => $dt], 'x', 'Datum');
    if (q1('SELECT 1 FROM practice_hours WHERE student_id = ? AND date = ? AND area = ?', [$sid, $d, $vals[0]])) { $skip++; continue; }
    $nidv = nid(); $newIds[] = $nidv;
    q('INSERT INTO practice_hours (id, student_id, date, area, hours, signer, shift, note, created_by, created) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge([$nidv, $sid, $d], $vals, [$u['id'], now_iso()]));
    $n++;
  }
  db()->commit();
  out(['saved' => $n, 'skipped' => $skip, 'ids' => $newIds]);
}
case 'hours_save': {
  $u = need_login();
  $r = q1('SELECT * FROM practice_hours WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Eintrag nicht gefunden.', 404);
  folder_write($u, $r['student_id']);
  if ($u['role'] === 'schueler' && ($r['student_id'] !== $u['id'] || $r['verified_at'])) fail('Geprüfte Einträge können nur von der Schule geändert werden.', 403);
  if ($u['role'] === 'schueler' && $r['sig_id']) fail('Dieser Tag wurde bereits digital unterschrieben und kann nicht mehr geändert werden.', 403);
  $vals = hours_vals($in);
  q('UPDATE practice_hours SET date = ?, area = ?, hours = ?, signer = ?, shift = ?, note = ? WHERE id = ?', array_merge([d($in, 'date', 'Datum')], $vals, [$r['id']]));
  out();
}
case 'hours_delete': {
  $u = need_login();
  $ids = array_values(array_filter(array_map('strval', is_array($in['ids'] ?? null) ? $in['ids'] : [s($in, 'id', 32)])));
  foreach ($ids as $id) {
    $r = q1('SELECT * FROM practice_hours WHERE id = ?', [$id]); if (!$r) continue;
    folder_write($u, $r['student_id']);
    if ($u['role'] === 'schueler' && ($r['student_id'] !== $u['id'] || $r['verified_at'])) fail('Geprüfte Einträge können nur von der Schule gelöscht werden.', 403);
    if ($u['role'] === 'schueler' && $r['sig_id']) fail('Digital unterschriebene Tage können nur von der Schule gelöscht werden.', 403);
    q('DELETE FROM practice_hours WHERE id = ?', [$id]);
  }
  out();
}
case 'hours_verify': {
  $u = need('grades_edit');
  $ids = array_values(array_filter(array_map('strval', is_array($in['ids'] ?? null) ? $in['ids'] : [])));
  if (count($ids) > 2000) fail('Zu viele Einträge auf einmal.');
  $on = !empty($in['verified']);
  $tbl = ($in['kind'] ?? '') === 'pa' ? 'practice_pa' : 'practice_hours';
  foreach (array_chunk($ids, 400) as $ch) q('UPDATE ' . $tbl . ' SET verified_by = ?, verified_at = ? WHERE id IN (' . inq($ch) . ')', array_merge([$on ? $u['id'] : null, $on ? now_iso() : null], $ch));
  out();
}
case 'pa_save': {
  $u = need_login();
  $area = s($in, 'area', 20); if (!area_ok($area)) fail('Bitte ein Fachgebiet wählen.');
  $pa_a = area_def($area, $u['role'] === 'schueler' ? $u['id'] : s($in, 'studentId', 32)); if ($pa_a && (!empty($pa_a['noPa']) || !empty($pa_a['opt']))) fail($pa_a['n'] . ' hat keine eigenen Praxisanleitungsstunden.');
  $title = s($in, 'title', 120); if ($title === '') fail('Bitte eine Überschrift angeben.');
  $h = (float)($in['hours'] ?? 0); if ($h <= 0 || $h > 24) fail('Die Dauer muss zwischen 0,25 und 24 Stunden liegen.');
  $signer = s($in, 'signer', 80); if ($signer === '' && empty($in['digital']) && sig_on()) fail('Jede Praxisanleitung muss von einer/einem Praxisanleiter:in unterschrieben werden – bitte den Namen eintragen.');
  $vals = [d($in, 'date', 'Datum'), $area, round($h, 2), $title, s($in, 'descr', 2000), $signer];
  $id = s($in, 'id', 32);
  if ($id !== '') {
    $r = q1('SELECT * FROM practice_pa WHERE id = ?', [$id]); if (!$r) fail('Eintrag nicht gefunden.', 404);
    folder_write($u, $r['student_id']);
    if ($u['role'] === 'schueler' && ($r['student_id'] !== $u['id'] || $r['verified_at'])) fail('Bestätigte Praxisanleitungen können nur von der Schule geändert werden.', 403);
    if ($u['role'] === 'schueler' && $r['sig_id']) fail('Diese Praxisanleitung wurde bereits digital unterschrieben und kann nicht mehr geändert werden.', 403);
    q('UPDATE practice_pa SET date = ?, area = ?, hours = ?, title = ?, descr = ?, signer = ? WHERE id = ?', array_merge($vals, [$id]));
  } else {
    $sid = folder_write($u, s($in, 'studentId', 32)); $id = nid();
    q('INSERT INTO practice_pa (id, student_id, date, area, hours, title, descr, signer, created_by, created) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge([$id, $sid], $vals, [$u['id'], now_iso()]));
  }
  out(['id' => $id]);
}
case 'pa_delete': {
  $u = need_login();
  $r = q1('SELECT * FROM practice_pa WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Eintrag nicht gefunden.', 404);
  folder_write($u, $r['student_id']);
  if ($u['role'] === 'schueler' && ($r['student_id'] !== $u['id'] || $r['verified_at'])) fail('Bestätigte Praxisanleitungen können nur von der Schule gelöscht werden.', 403);
  if ($u['role'] === 'schueler' && $r['sig_id']) fail('Digital unterschriebene Praxisanleitungen können nur von der Schule gelöscht werden.', 403);
  q('DELETE FROM practice_pa WHERE id = ?', [$r['id']]);
  out();
}
case 'folder_meta_save': {
  $u = need_login(); $sid = folder_write($u, s($in, 'studentId', 32));
  $m = folder_meta(q1('SELECT folder_meta FROM users WHERE id = ?', [$sid]));
  if (array_key_exists('employer', $in)) {
    if ($u['role'] === 'schueler' && !pm()) fail('Das Anstellungs-Krankenhaus legt die Schule fest.', 403);
    $e = s($in, 'employer', 32); if ($e === '') unset($m['employer']); else { if (!q1("SELECT 1 FROM records WHERE kind = 'facility' AND id = ?", [$e])) fail('Bitte eine Einrichtung aus den Stammdaten wählen.'); $m['employer'] = $e; }
  }
  $wpa = array_values(array_filter(program_of_student($sid)['areas'], function ($a) { return !empty($a['wp']); }));
  foreach ($wpa as $a) { $k = $a['k']; if (!array_key_exists($k, $in)) continue; $v = s($in, $k, 80); if ($v === '') { unset($m[$k]); continue; }
    if (($a['choiceMode'] ?? '') === 'list') { $hit = null; foreach ($a['choices'] ?? [] as $c) if (mb_strtolower($c) === mb_strtolower($v)) $hit = $c; if ($hit === null) fail($a['n'] . ': Bitte eine der vorgegebenen Möglichkeiten wählen (' . implode(', ', $a['choices'] ?? []) . ').'); $v = $hit; }
    if (!empty($a['noRepeat'])) foreach ($wpa as $b) if ($b['k'] !== $k && !empty($m[$b['k']]) && mb_strtolower($m[$b['k']]) === mb_strtolower($v)) fail('„' . $v . '“ ist bereits für ' . $b['n'] . ' gewählt – bitte ein anderes Fachgebiet wählen.');
    $m[$k] = $v; }
  q('UPDATE users SET folder_meta = ? WHERE id = ?', [json_encode($m ?: (object)[], JSON_UNESCAPED_UNICODE), $sid]);
  out();
}
case 'sig_create': {
  $u = need_login(); if (!sig_on()) fail('Digitale Unterschriften sind in diesem Portal ausgeschaltet.', 403); $sid = folder_write($u, s($in, 'studentId', 32));
  $st = q1('SELECT * FROM users WHERE id = ?', [$sid]); $meta = folder_meta($st);
  $kind = s($in, 'kind', 10); $mode = s($in, 'mode', 10) === 'geraet' ? 'geraet' : 'link';
  $sum = ['student' => $st['name'], 'kind' => $kind]; $part = -1; $snap = null;
  if ($kind === 'hours') {
    $ids = array_values(array_unique(array_filter(array_map('strval', is_array($in['ids'] ?? null) ? $in['ids'] : []))));
    if (!$ids || count($ids) > 400) fail('Bitte die Tage auswählen, die unterschrieben werden sollen.');
    $rows = qa('SELECT * FROM practice_hours WHERE student_id = ? AND sig_id IS NULL AND id IN (' . inq($ids) . ') ORDER BY date', array_merge([$sid], $ids));
    if (!$rows) fail('Diese Tage sind bereits unterschrieben.');
    $ids = array_column($rows, 'id');
    $sum['area'] = area_label($rows[0]['area'], $meta, $sid); $sum['days'] = array_map(function ($r) use ($meta, $sid) { return ['date' => $r['date'], 'hours' => (float)$r['hours'], 'shift' => $r['shift'], 'area' => area_label($r['area'], $meta, $sid)]; }, $rows);
    $sum['total'] = array_sum(array_map(function ($r) { return (float)$r['hours']; }, $rows));
    $sum['title'] = 'Einsatznachweis – ' . count($rows) . (count($rows) === 1 ? ' Tag' : ' Tage');
  } elseif ($kind === 'pa') {
    $r = q1('SELECT * FROM practice_pa WHERE id = ? AND student_id = ?', [s($in, 'id', 32), $sid]); if (!$r) fail('Praxisanleitung nicht gefunden.', 404);
    if ($r['sig_id']) fail('Diese Praxisanleitung ist bereits unterschrieben.');
    $ids = [$r['id']]; $sum += ['title' => 'Praxisanleitung: ' . $r['title'], 'pa' => ['title' => $r['title'], 'descr' => $r['descr'], 'date' => $r['date'], 'hours' => (float)$r['hours'], 'area' => area_label($r['area'], $meta, $sid)]];
  } elseif ($kind === 'pdoc') {
    $r = q1('SELECT * FROM pdocs WHERE id = ? AND student_id = ?', [s($in, 'id', 32), $sid]); if (!$r) fail('Dokument nicht gefunden.', 404);
    $part = (int)($in['part'] ?? 0); $part = $part === 99 ? 99 : max(0, min(20, $part)); $ids = [$r['id']]; $snap = $r['data'];
    $d = json_decode($r['data'], true) ?: []; if (!empty($d['_sig'][(string)$part])) fail('Dieser Abschnitt ist bereits unterschrieben.');
    $sum += ['title' => ($r['kind'] === 'testat' ? 'Testat' : 'Dokumentation praktischer Einsatz') . ' – ' . s($in, 'partTitle', 80), 'doc' => ['title' => $r['title'], 'part' => s($in, 'partTitle', 80), 'lines' => array_slice(array_values(array_filter(is_array($in['lines'] ?? null) ? $in['lines'] : [], 'is_array')), 0, 40)]];
  } else fail('Unbekannte Art.');
  $role = s($in, 'role', 40); if ($role !== '' && !in_array($role, SIG_ROLES, true)) $role = '';
  $sum['role'] = $role;
  if (strlen(json_encode($sum, JSON_UNESCAPED_UNICODE)) > 60000) fail('Zu viele Angaben für eine Unterschrift.');
  q("UPDATE signatures SET status = 'ersetzt' WHERE student_id = ? AND kind = ? AND status = 'offen' AND targets = ? AND part = ?", [$sid, $kind, json_encode($ids), $part]);
  $tok = bin2hex(random_bytes(16)); $id = nid();
  q('INSERT INTO signatures (id, student_id, kind, targets, part, summary, snapshot, token_hash, mode, expires, created_by, created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
    [$id, $sid, $kind, json_encode($ids), $part, json_encode($sum, JSON_UNESCAPED_UNICODE), $snap, hash('sha256', $tok), $mode, time() + ($mode === 'geraet' ? 7200 : 14 * 86400), $u['id'], now_iso()]);
  out(['id' => $id, 'token' => $tok, 'expires' => time() + ($mode === 'geraet' ? 7200 : 14 * 86400)]);
}
case 'sig_revoke': {
  $u = need_login(); $r = q1('SELECT * FROM signatures WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Nicht gefunden.', 404);
  folder_write($u, $r['student_id']);
  if ($r['status'] !== 'offen') fail('Diese Anfrage ist nicht mehr offen.');
  q("UPDATE signatures SET status = 'zurückgezogen' WHERE id = ?", [$r['id']]); out();
}
case 'sig_info': {
  sig_throttle(); $r = sig_by_token((string)($_GET['t'] ?? ''));
  $st = $r['status'] === 'offen' && (int)$r['expires'] < time() ? 'abgelaufen' : $r['status'];
  out(['status' => $st, 'summary' => json_decode($r['summary'], true), 'review' => $r['kind'] === 'pdoc' && (int)$r['part'] === 99, 'mode' => $r['mode'], 'expires' => (int)$r['expires'], 'signer' => $st === 'unterschrieben' ? $r['signer_name'] : null, 'roles' => SIG_ROLES]);
}
case 'sig_submit': {
  sig_throttle(); $r = sig_by_token(s($in, 't', 64));
  if ($r['status'] !== 'offen') fail($r['status'] === 'unterschrieben' ? 'Hier wurde bereits unterschrieben.' : 'Dieser Unterschriften-Link ist nicht mehr gültig.', 409);
  if ((int)$r['expires'] < time()) fail('Dieser Unterschriften-Link ist abgelaufen. Bitte den/die Auszubildende:n um einen neuen Link bitten.', 410);
  $name = s($in, 'name', 80); if (mb_strlen($name) < 3) fail('Bitte den vollständigen Namen angeben.');
  $role = s($in, 'role', 40); if (!in_array($role, SIG_ROLES, true)) fail('Bitte die Funktion auswählen.');
  $comment = cut(trim((string)($in['comment'] ?? '')), 2000);
  if (($in['decision'] ?? '') === 'return') {
    if ($r['kind'] !== 'pdoc') fail('Zurückgeben ist nur bei Berichten möglich.');
    if (mb_strlen($comment) < 3) fail('Bitte kurz begründen, was überarbeitet werden soll.');
    $ids = json_decode($r['targets'], true) ?: []; $p = q1('SELECT * FROM pdocs WHERE id = ? AND student_id = ?', [$ids[0] ?? '', $r['student_id']]);
    if ($p) { $d = json_decode($p['data'], true) ?: []; $d['_reviews'] = array_slice(array_merge(is_array($d['_reviews'] ?? null) ? $d['_reviews'] : [], [['name' => $name, 'role' => $role, 'comment' => $comment, 'at' => now_iso(), 'decision' => 'zurück']]), -30);
      $m = json_decode($p['meta'], true) ?: []; $m['returned'] = true; $m['approved'] = false;
      q("UPDATE pdocs SET data = ?, meta = ?, status = 'entwurf', updated = ? WHERE id = ?", [json_encode($d, JSON_UNESCAPED_UNICODE), json_encode($m, JSON_UNESCAPED_UNICODE), now_iso(), $p['id']]); }
    q("UPDATE signatures SET status = 'zurückgegeben', signer_name = ?, signer_role = ?, signed_at = ?, ip = ?, comment = ? WHERE id = ?", [$name, $role, now_iso(), client_ip(), $comment, $r['id']]);
    out(['returned' => true]);
  }
  if (empty($in['confirm'])) fail('Bitte die Richtigkeit der Angaben bestätigen.');
  $img = (string)($in['image'] ?? ''); if (strpos($img, 'data:image/png;base64,') !== 0) fail('Bitte unterschreiben.');
  $bin = base64_decode(substr($img, 22), true); if ($bin === false || strlen($bin) > 600000 || strlen($bin) < 200) fail('Die Unterschrift konnte nicht gelesen werden.');
  $info = @getimagesizefromstring($bin); if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 2000 || $info[1] > 1000) fail('Die Unterschrift konnte nicht gelesen werden.');
  if ((float)($in['ink'] ?? 0) < 0.002) fail('Die Unterschrift ist zu kurz – bitte vollständig unterschreiben.');
  $stored = 'sig_' . bin2hex(random_bytes(12)); if (file_put_contents(DATA_DIR . '/files/' . $stored, $bin) === false) fail('Speichern fehlgeschlagen.', 500);
  $ids = json_decode($r['targets'], true) ?: []; $now = now_iso();
  db()->beginTransaction();
  if ($r['kind'] === 'hours') q('UPDATE practice_hours SET sig_id = ?, signer = ? WHERE student_id = ? AND sig_id IS NULL AND id IN (' . inq($ids) . ')', array_merge([$r['id'], $name, $r['student_id']], $ids));
  elseif ($r['kind'] === 'pa') q('UPDATE practice_pa SET sig_id = ?, signer = ? WHERE student_id = ? AND sig_id IS NULL AND id IN (' . inq($ids) . ')', array_merge([$r['id'], $name, $r['student_id']], $ids));
  else { $p = q1('SELECT * FROM pdocs WHERE id = ? AND student_id = ?', [$ids[0] ?? '', $r['student_id']]);
    if ($p) { $d = json_decode($p['data'], true) ?: []; if (!isset($d['_sig']) || !is_array($d['_sig'])) $d['_sig'] = [];
      $d['_sig'][(string)$r['part']] = ['id' => $r['id'], 'name' => $name, 'role' => $role, 'at' => $now, 'comment' => $comment];
      if ($comment !== '') $d['_reviews'] = array_slice(array_merge(is_array($d['_reviews'] ?? null) ? $d['_reviews'] : [], [['name' => $name, 'role' => $role, 'comment' => $comment, 'at' => $now, 'decision' => 'freigegeben']]), -30);
      $m = json_decode($p['meta'], true) ?: []; if ((int)$r['part'] === 99) { $m['approved'] = true; $m['reviewer'] = $name; $m['returned'] = false; }
      q('UPDATE pdocs SET data = ?, meta = ?, updated = ? WHERE id = ?', [json_encode($d, JSON_UNESCAPED_UNICODE), json_encode($m, JSON_UNESCAPED_UNICODE), $now, $p['id']]); } }
  q("UPDATE signatures SET status = 'unterschrieben', signer_name = ?, signer_role = ?, stored = ?, signed_at = ?, ip = ?, comment = ? WHERE id = ?", [$name, $role, $stored, $now, client_ip(), $comment, $r['id']]);
  db()->commit();
  out(['signedAt' => $now]);
}
case 'sig_img': {
  $u = need_login(); $r = q1('SELECT * FROM signatures WHERE id = ?', [(string)($_GET['id'] ?? '')]); if (!$r || !$r['stored']) fail('Nicht gefunden.', 404);
  folder_read($u, $r['student_id']); if ($u['role'] === 'schueler' && $r['student_id'] !== $u['id']) fail('Dafür fehlt dir die Berechtigung.', 403);
  $path = DATA_DIR . '/files/' . basename($r['stored']);
  header('Content-Type: image/png'); header('Cache-Control: private, max-age=31536000, immutable'); header('Content-Length: ' . filesize($path));
  while (ob_get_level()) ob_end_clean(); readfile($path); exit;
}
case 'practice_settings_save': {
  need('grades_edit');
  $pk = s($in, 'program', 12) ?: 'ota'; if (!program_exists($pk)) fail('Unbekannter Ausbildungsgang.');
  $areas = program($pk)['areas']; $inA = is_array($in['areas'] ?? null) ? $in['areas'] : [];
  foreach ($areas as &$a) { if (!isset($inA[$a['k']]) || !is_array($inA[$a['k']])) continue; $a['min'] = (int)($inA[$a['k']]['min'] ?? $a['min']); $a['max'] = (int)($inA[$a['k']]['max'] ?? 0); }
  unset($a); $areas = program_area_clean($areas, $pk);
  $pct = (float)($in['paPct'] ?? program($pk)['paPct']); if ($pct < 0 || $pct > 100) fail('Der PA-Anteil muss zwischen 0 und 100 % liegen.');
  $cfg = get_setting('program_cfg', []); $c = is_array($cfg[$pk] ?? null) ? $cfg[$pk] : []; $c['areaList'] = $areas; $c['paPct'] = $pct; unset($c['areas']); $cfg[$pk] = $c; set_setting('program_cfg', $cfg);
  if ($pk === 'ota') set_setting('pa_pct', $pct);
  out();
}
case 'program_areas_save': {
  need('grades_edit');
  $pk = s($in, 'program', 12); if (!program_exists($pk)) fail('Unbekannter Ausbildungsgang.');
  $areas = program_area_clean(is_array($in['areas'] ?? null) ? $in['areas'] : [], $pk);
  $removed = array_diff(array_column(program($pk)['areas'], 'k'), array_column($areas, 'k'));
  if ($removed && ($st = program_students($pk))) {
    $used = qcol('SELECT DISTINCT area FROM practice_hours WHERE area IN (' . inq(array_values($removed)) . ') AND student_id IN (' . inq($st) . ') UNION SELECT DISTINCT area FROM practice_pa WHERE area IN (' . inq(array_values($removed)) . ') AND student_id IN (' . inq($st) . ')', array_merge(array_values($removed), $st, array_values($removed), $st));
    if ($used) { $nm = []; foreach (program($pk)['areas'] as $a) if (in_array($a['k'], $used, true)) $nm[] = $a['n']; fail('Für „' . implode('“, „', $nm) . '“ sind bereits Stunden eingetragen – der Einsatz kann nicht entfernt werden. Tipp: umbenennen oder auf 0 Std. setzen.'); }
  }
  $cfg = get_setting('program_cfg', []); $c = is_array($cfg[$pk] ?? null) ? $cfg[$pk] : []; $c['areaList'] = $areas; unset($c['areas']); $cfg[$pk] = $c; set_setting('program_cfg', $cfg);
  out();
}
case 'program_def_save': {
  need('grades_edit');
  $pk = s($in, 'program', 12); if (!program_exists($pk)) fail('Unbekannter Ausbildungsgang.');
  $d = is_array($in['def'] ?? null) ? $in['def'] : []; $o = [];
  $o['n'] = cut(trim((string)($d['n'] ?? '')), 120); if ($o['n'] === '') fail('Bitte eine Bezeichnung angeben.');
  $o['short'] = cut(trim((string)($d['short'] ?? '')), 10); if ($o['short'] === '') fail('Bitte ein Kürzel angeben (max. 10 Zeichen).');
  foreach (['law' => 200, 'paNote' => 400, 'exam' => 400, 'ksName' => 40] as $f => $l) $o[$f] = cut(trim((string)($d[$f] ?? '')), $l);
  if ($o['ksName'] === '') $o['ksName'] = 'Kompetenzschwerpunkt';
  foreach (['months' => [1, 120], 'theory' => [0, 10000], 'practice' => [0, 10000]] as $f => [$lo, $hi]) { $v = (int)($d[$f] ?? 0); if ($v < $lo || $v > $hi) fail('Ungültiger Wert: ' . $f); $o[$f] = $v; }
  $pct = (float)($d['paPct'] ?? 0); if ($pct < 0 || $pct > 100) fail('Der PA-Anteil muss zwischen 0 und 100 % liegen.'); $o['paPct'] = $pct;
  $n1 = (int)($d['nightMin'] ?? 0); $n2 = (int)($d['nightMax'] ?? 0); if ($n1 < 0 || $n2 < 0 || $n1 > 2000 || $n2 > 2000 || ($n2 && $n2 < $n1)) fail('Ungültige Nachtdienst-Stunden.'); $o['night'] = $n1 || $n2 ? [$n1, $n2 ?: $n1] : null;
  $o['testat'] = !empty($d['testat']);
  $o['notes'] = array_values(array_filter(array_map(function ($x) { return cut(trim((string)$x), 300); }, is_array($d['notes'] ?? null) ? $d['notes'] : []), 'strlen')); if (count($o['notes']) > 20) fail('Höchstens 20 Hinweise.');
  $cfg = get_setting('program_cfg', []); $c = is_array($cfg[$pk] ?? null) ? $cfg[$pk] : []; $c['def'] = $o; unset($c['theory'], $c['paPct']); $cfg[$pk] = $c; set_setting('program_cfg', $cfg);
  if ($pk === 'ota') set_setting('pa_pct', $pct);
  out();
}
case 'program_create': {
  need('grades_edit');
  $n = cut(trim((string)($in['n'] ?? '')), 120); $sh = cut(trim((string)($in['short'] ?? '')), 10); if ($n === '' || $sh === '') fail('Bitte Bezeichnung und Kürzel angeben.');
  $cu = get_setting('custom_programs', []); if (!is_array($cu)) $cu = []; if (count($cu) >= 40) fail('Höchstens 40 eigene Ausbildungsgänge.');
  $base = s($in, 'base', 12);
  if ($base !== '') { if (!program_exists($base)) fail('Unbekannte Vorlage.'); $b = program($base); $p = []; foreach (array_merge(PROG_FIELDS, ['areas', 'ks', 'subjects']) as $f) $p[$f] = $b[$f] ?? null; }
  else $p = ['law' => '', 'months' => 36, 'theory' => 0, 'practice' => 0, 'paPct' => 10, 'paNote' => '', 'night' => null, 'testat' => false, 'ksName' => 'Kompetenzschwerpunkt', 'ks' => ['KS I', 'KS II', 'KS III'], 'subjects' => [], 'exam' => '', 'notes' => [],
    'areas' => [['k' => 'orient', 'n' => 'Orientierungseinsatz', 'min' => 80], ['k' => 'x' . bin2hex(random_bytes(3)), 'n' => 'Einsatz 1', 'min' => 200]]];
  $p['n'] = $n; $p['short'] = $sh; $p['areas'] = program_area_clean($p['areas'] ?: [], '');
  do { $k = 'c' . bin2hex(random_bytes(3)); } while (program_exists($k));
  $cu[$k] = $p; set_setting('custom_programs', $cu);
  $ord = get_setting('program_order', []); if (!is_array($ord) || !$ord) $ord = array_column(programs(true), 'k'); else $ord[] = $k; set_setting('program_order', array_values(array_unique($ord)));
  out(['key' => $k]);
}
case 'program_delete': {
  need('grades_edit');
  $pk = s($in, 'program', 12); $cu = get_setting('custom_programs', []);
  if (!is_array($cu) || !isset($cu[$pk])) fail('Nur selbst angelegte Ausbildungsgänge können gelöscht werden. Gesetzliche Berufe lassen sich ausblenden.');
  if (in_array($pk, team_programs(), true)) fail('Diesem Ausbildungsgang sind noch Kurse zugeordnet. Bitte zuerst die Zuordnung lösen.');
  if (default_program() === $pk) fail('Das ist der Standard-Ausbildungsgang. Bitte zuerst einen anderen als Standard festlegen.');
  unset($cu[$pk]); set_setting('custom_programs', (object)$cu);
  $cfg = get_setting('program_cfg', []); unset($cfg[$pk]); set_setting('program_cfg', (object)$cfg);
  set_setting('program_order', array_values(array_filter(get_setting('program_order', []), function ($k) use ($pk) { return $k !== $pk; })));
  out();
}
case 'program_order': {
  need('grades_edit');
  $ord = array_values(array_unique(array_filter(array_map('strval', is_array($in['order'] ?? null) ? $in['order'] : []), 'program_exists')));
  set_setting('program_order', $ord); out();
}
case 'program_cfg_save': {
  $u = need('grades_edit');
  $pk = s($in, 'program', 12); if (!program_exists($pk)) fail('Unbekannter Ausbildungsgang.');
  $cfg = get_setting('program_cfg', []); $c = is_array($cfg[$pk] ?? null) ? $cfg[$pk] : [];
  if (array_key_exists('ks', $in)) { $ks = array_values(array_filter(array_map(function ($x) { return cut(trim((string)$x), 40); }, is_array($in['ks']) ? $in['ks'] : []), 'strlen'));
    if (count($ks) > 30) fail('Höchstens 30 Einträge.'); if (!$ks) unset($c['ks']); else $c['ks'] = $ks; }
  if (array_key_exists('subjects', $in)) { $sb = array_values(array_unique(array_filter(array_map(function ($x) { return cut(trim((string)$x), 80); }, is_array($in['subjects']) ? $in['subjects'] : []), 'strlen')));
    if (count($sb) > 80) fail('Höchstens 80 Fächer.'); if (!$sb) unset($c['subjects']); else $c['subjects'] = $sb; }
  if (array_key_exists('active', $in) && $pk !== 'ota') $c['active'] = !empty($in['active']);
  if (array_key_exists('theory', $in)) { $t = (int)$in['theory']; if ($t < 0 || $t > 10000) fail('Ungültige Stundenzahl.'); $c['theory'] = $t; }
  if (!empty($in['reset'])) $c = [];
  $cfg[$pk] = $c; set_setting('program_cfg', $cfg);
  if (!empty($in['setDefault']) && is_super($u)) set_setting('default_program', $pk);
  out();
}
case 'program_assign': {
  $u = need('grades_edit');
  $t = team_or_fail(s($in, 'teamId', 32)); if ($t['parent_id']) fail('Ausbildungsgänge werden dem Hauptkurs zugeordnet.');
  $pk = s($in, 'program', 12); $tp = team_programs();
  if ($pk === '') unset($tp[$t['id']]); else { if (!program_exists($pk)) fail('Unbekannter Ausbildungsgang.'); $tp[$t['id']] = $pk; }
  set_setting('team_programs', (object)$tp); out();
}
case 'brand_save': {
  $u = need_login(); if (!is_super($u) && !can($u, 'reports_edit')) fail('Dafür fehlt dir die Berechtigung.', 403);
  $b = brand_raw();
  $b['name'] = s($in, 'name', 120) ?: 'Bildungszentrum'; $b['sub'] = s($in, 'sub', 160); $b['address'] = s($in, 'address', 300); $b['footer'] = s($in, 'footer', 300);
  $b['color'] = color_in($in, 'color') ?: '#0e7480'; $b['style'] = in_array(s($in, 'style', 12), ['klassisch', 'modern', 'schlicht'], true) ? s($in, 'style', 12) : 'modern';
  $b['logoPos'] = s($in, 'logoPos', 8) === 'right' ? 'right' : 'left'; $b['logoH'] = max(8, min(40, (int)($in['logoH'] ?? 16)));
  set_setting('brand', $b); out(['brand' => brand()]);
}
case 'logo_upload': {
  $u = need_login(); if (!is_super($u) && !can($u, 'reports_edit')) fail('Dafür fehlt dir die Berechtigung.', 403);
  if (empty($_FILES['image'])) fail('Kein Bild empfangen.');
  $f = $_FILES['image']; if ((int)$f['error'] !== UPLOAD_ERR_OK) fail('Das Logo konnte nicht hochgeladen werden.');
  if ((int)$f['size'] > 2 * 1048576) fail('Das Logo ist zu groß (max. 2 MB).');
  $info = @getimagesize($f['tmp_name']);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $info[0] > 6000 || $info[1] > 6000) fail('Bitte ein Logo als PNG, JPG, WebP oder GIF hochladen.');
  $stored = 'logo_' . bin2hex(random_bytes(10));
  if (!move_uploaded_file($f['tmp_name'], DATA_DIR . '/files/' . $stored)) fail('Das Logo konnte nicht gespeichert werden.', 500);
  $b = brand_raw(); if (!empty($b['logo']) && is_string($b['logo'])) @unlink(DATA_DIR . '/files/' . basename($b['logo']));
  $b['logo'] = $stored; $b['logoV'] = time(); set_setting('brand', $b); out(['brand' => brand()]);
}
case 'logo_remove': {
  $u = need_login(); if (!is_super($u) && !can($u, 'reports_edit')) fail('Dafür fehlt dir die Berechtigung.', 403);
  $b = brand_raw(); if (!empty($b['logo']) && is_string($b['logo'])) @unlink(DATA_DIR . '/files/' . basename($b['logo'])); unset($b['logo']); set_setting('brand', $b); out(['brand' => brand()]);
}
case 'logo': {
  $b = brand_raw(); if (empty($b['logo']) || !is_string($b['logo'])) fail('Kein Logo.', 404);
  $path = DATA_DIR . '/files/' . basename($b['logo']); $info = @getimagesize($path); if (!$info) fail('Kein Logo.', 404);
  header('Content-Type: ' . image_type_to_mime_type($info[2])); header('Cache-Control: public, max-age=31536000, immutable'); header('X-Content-Type-Options: nosniff'); header('Content-Length: ' . filesize($path));
  while (ob_get_level()) ob_end_clean(); readfile($path); exit;
}
case 'pdoc': {
  $u = need_login();
  $r = q1('SELECT * FROM pdocs WHERE id = ?', [(string)($_GET['id'] ?? '')]); if (!$r) fail('Dokument nicht gefunden.', 404);
  if (folder_read($u, $r['student_id']) !== $r['student_id']) fail('Dafür fehlt dir die Berechtigung.', 403);
  out(['doc' => ['id' => $r['id'], 'studentId' => $r['student_id'], 'kind' => $r['kind'], 'title' => $r['title'], 'status' => $r['status'], 'data' => json_decode($r['data'], true) ?: (object)[], 'updated' => $r['updated'], 'updatedBy' => $r['updated_by'], 'verifiedBy' => $r['verified_by'], 'verifiedAt' => $r['verified_at']]]);
}
case 'pdoc_create': {
  $u = need_login(); $sid = folder_write($u, s($in, 'studentId', 32));
  $kind = s($in, 'kind', 10); if (!in_array($kind, PDOC_KINDS, true)) fail('Unbekannte Dokumentart.');
  $id = nid();
  $meta = json_encode(is_array($in['meta'] ?? null) ? $in['meta'] : (object)[], JSON_UNESCAPED_UNICODE);
  q('INSERT INTO pdocs (id, student_id, kind, title, data, meta, status, created_by, created, updated, updated_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
    [$id, $sid, $kind, s($in, 'title', 120), json_encode(is_array($in['data'] ?? null) ? $in['data'] : (object)[], JSON_UNESCAPED_UNICODE), $meta, 'entwurf', $u['id'], now_iso(), now_iso(), $u['id']]);
  out(['id' => $id]);
}
case 'pdoc_save': {
  $u = need_login();
  $r = q1('SELECT * FROM pdocs WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Dokument nicht gefunden.', 404);
  folder_write($u, $r['student_id']);
  if ($u['role'] === 'schueler' && ($r['student_id'] !== $u['id'] || $r['status'] === 'geprueft')) fail('Dieses Dokument wurde von der Schule geprüft und ist gesperrt.', 403);
  $nd = is_array($in['data'] ?? null) ? $in['data'] : []; $od = json_decode($r['data'], true) ?: [];
  unset($nd['_sig']); if (!empty($od['_sig'])) $nd['_sig'] = $od['_sig'];
  $data = json_encode($nd ?: (object)[], JSON_UNESCAPED_UNICODE);
  $meta = json_encode(is_array($in['meta'] ?? null) ? $in['meta'] : (object)[], JSON_UNESCAPED_UNICODE);
  if (strlen($data) > 400000) fail('Das Dokument ist zu groß.');
  q('UPDATE pdocs SET data = ?, meta = ?, title = ?, updated = ?, updated_by = ? WHERE id = ?', [$data, cut($meta, 4000), s($in, 'title', 120), now_iso(), $u['id'], $r['id']]);
  out(['updated' => now_iso()]);
}
case 'pdoc_status': {
  $u = need_login();
  $r = q1('SELECT * FROM pdocs WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Dokument nicht gefunden.', 404);
  folder_write($u, $r['student_id']);
  $st = s($in, 'status', 20); if (!in_array($st, PDOC_STATUS, true)) fail('Ungültiger Status.');
  if ($u['role'] === 'schueler' && ($st === 'geprueft' || $r['status'] === 'geprueft')) fail('Nur die Schule kann Dokumente prüfen.', 403);
  q('UPDATE pdocs SET status = ?, verified_by = ?, verified_at = ? WHERE id = ?', [$st, $st === 'geprueft' ? $u['id'] : null, $st === 'geprueft' ? now_iso() : null, $r['id']]);
  out();
}
case 'pdoc_delete': {
  $u = need_login();
  $r = q1('SELECT * FROM pdocs WHERE id = ?', [s($in, 'id', 32)]); if (!$r) fail('Dokument nicht gefunden.', 404);
  folder_write($u, $r['student_id']);
  if ($u['role'] === 'schueler' && $r['status'] === 'geprueft') fail('Geprüfte Dokumente können nur von der Schule gelöscht werden.', 403);
  q('DELETE FROM pdocs WHERE id = ?', [$r['id']]);
  out();
}
case 'pimg_upload': {
  $u = need_login(); $sid = folder_write($u, s($_POST, 'studentId', 32));
  if (empty($_FILES['image']) || (int)$_FILES['image']['error'] !== UPLOAD_ERR_OK) fail('Das Bild konnte nicht hochgeladen werden.');
  if ((int)$_FILES['image']['size'] > 6 * 1048576) fail('Das Bild ist zu groß (max. 6 MB).');
  $info = @getimagesize($_FILES['image']['tmp_name']);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) fail('Bitte ein Bild im Format JPG, PNG oder WebP hochladen.');
  $stored = 'pimg_' . bin2hex(random_bytes(12));
  if (!move_uploaded_file($_FILES['image']['tmp_name'], DATA_DIR . '/files/' . $stored)) fail('Das Bild konnte nicht gespeichert werden.', 500);
  $id = nid(); q('INSERT INTO pimages (id, student_id, stored, created) VALUES (?,?,?,?)', [$id, $sid, $stored, now_iso()]);
  out(['id' => $id]);
}
case 'pimg': {
  $u = need_login();
  $r = q1('SELECT * FROM pimages WHERE id = ?', [(string)($_GET['id'] ?? '')]); if (!$r) fail('Bild nicht gefunden.', 404);
  folder_read($u, $r['student_id']); if ($u['role'] === 'schueler' && $r['student_id'] !== $u['id']) fail('Dafür fehlt dir die Berechtigung.', 403);
  $path = DATA_DIR . '/files/' . basename($r['stored']); $info = @getimagesize($path); if (!$info) fail('Bild nicht gefunden.', 404);
  header('Content-Type: ' . image_type_to_mime_type($info[2])); header('Cache-Control: private, max-age=31536000, immutable'); header('Content-Length: ' . filesize($path));
  while (ob_get_level()) ob_end_clean(); readfile($path); exit;
}
case 'avatar_upload': {
  $u = need_login();
  if (empty($_FILES['image'])) fail('Kein Bild empfangen.');
  $teamId = s($_POST, 'teamId', 32);
  if ($teamId !== '') { $t = team_or_fail($teamId); if (!can_manage_team($u, $t)) fail('Nur wer das Team verwaltet, kann das Teambild ändern.', 403); }
  $f = $_FILES['image'];
  if ((int)$f['error'] !== UPLOAD_ERR_OK) fail('Das Bild konnte nicht hochgeladen werden.');
  if ((int)$f['size'] > 3 * 1048576) fail('Das Bild ist zu groß (max. 3 MB).');
  $info = @getimagesize($f['tmp_name']);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] > 6000 || $info[1] > 6000) fail('Bitte ein Bild im Format JPG, PNG oder WebP hochladen.');
  $stored = 'img_' . bin2hex(random_bytes(12));
  if (!move_uploaded_file($f['tmp_name'], DATA_DIR . '/files/' . $stored)) fail('Das Bild konnte nicht gespeichert werden.', 500);
  $old = $teamId !== '' ? q1('SELECT avatar FROM teams WHERE id = ?', [$teamId]) : q1('SELECT avatar FROM users WHERE id = ?', [$u['id']]);
  if ($old && $old['avatar']) @unlink(DATA_DIR . '/files/' . basename($old['avatar']));
  if ($teamId !== '') q('UPDATE teams SET avatar = ? WHERE id = ?', [$stored, $teamId]); else q('UPDATE users SET avatar = ? WHERE id = ?', [$stored, $u['id']]);
  out();
}
case 'avatar_remove': {
  $u = need_login();
  $teamId = s($in, 'teamId', 32);
  if ($teamId !== '') { $t = team_or_fail($teamId); if (!can_manage_team($u, $t)) fail('Dafür fehlt dir die Berechtigung.', 403); $old = $t['avatar']; q('UPDATE teams SET avatar = NULL WHERE id = ?', [$teamId]); }
  else { $old = q1('SELECT avatar FROM users WHERE id = ?', [$u['id']])['avatar']; q('UPDATE users SET avatar = NULL WHERE id = ?', [$u['id']]); }
  if ($old) @unlink(DATA_DIR . '/files/' . basename($old));
  out();
}
case 'img': {
  $iu = need_login();
  $r = isset($_GET['t']) ? q1('SELECT avatar FROM teams WHERE id = ?', [(string)$_GET['t']]) : q1('SELECT * FROM users WHERE id = ?', [(string)($_GET['u'] ?? '')]);
  if (!$r || !$r['avatar']) fail('Kein Bild.', 404);
  if (!isset($_GET['t']) && photo_hidden($r, $iu)) fail('Kein Bild.', 404);
  $path = DATA_DIR . '/files/' . basename($r['avatar']);
  $info = @getimagesize($path); if (!$info) fail('Kein Bild.', 404);
  header('Content-Type: ' . image_type_to_mime_type($info[2]));
  header('Cache-Control: private, max-age=31536000, immutable');
  header('Content-Length: ' . filesize($path));
  while (ob_get_level()) ob_end_clean();
  readfile($path);
  exit;
}
case 'assign_save': {
  $u = need('teams_post');
  $id = s($in, 'id', 32);
  $t = need_team_access($u, s($in, 'teamId', 32, 'Team'));
  $due = s($in, 'due', 16);
  if (!preg_match('/^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d$/', $due)) fail('Bitte eine gültige Abgabefrist angeben.');
  $vals = [s($in, 'title', 120, 'Titel'), s($in, 'body', 5000), $due];
  if ($id !== '') {
    $a = q1('SELECT * FROM assignments WHERE id = ?', [$id]); if (!$a) fail('Aufgabe nicht gefunden.', 404);
    if ($a['created_by'] !== $u['id'] && !can_manage_team($u, team_or_fail($a['team_id']))) fail('Dafür fehlt dir die Berechtigung.', 403);
    q('UPDATE assignments SET title = ?, body = ?, due = ? WHERE id = ?', array_merge($vals, [$id]));
  } else q('INSERT INTO assignments (title, body, due, id, team_id, created_by, created) VALUES (?,?,?,?,?,?,?)', array_merge($vals, [nid(), $t['id'], $u['id'], now_iso()]));
  out();
}
case 'assign_delete': {
  $u = need_login();
  $a = q1('SELECT * FROM assignments WHERE id = ?', [s($in, 'id', 32)]); if (!$a) fail('Aufgabe nicht gefunden.', 404);
  if ($a['created_by'] !== $u['id'] && !can_manage_team($u, team_or_fail($a['team_id']))) fail('Dafür fehlt dir die Berechtigung.', 403);
  foreach (sub_files_for('a.id = ?', [$a['id']]) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  q('DELETE FROM assignments WHERE id = ?', [$a['id']]);
  out();
}
case 'submit': {
  $u = need_login();
  if ($u['role'] !== 'schueler') fail('Abgaben sind nur für Schüler*innen.', 403);
  if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) fail('Die Datei ist zu groß für die Servereinstellungen des Hosters.', 413);
  $a = q1('SELECT * FROM assignments WHERE id = ?', [s($_POST, 'assignmentId', 32)]); if (!$a) fail('Aufgabe nicht gefunden.', 404);
  need_team_access($u, $a['team_id']);
  @set_time_limit(0);
  $text = s($_POST, 'text', 10000);
  $old = q1('SELECT * FROM submissions WHERE assignment_id = ? AND student_id = ?', [$a['id'], $u['id']]);
  $file = (!empty($_FILES['file']) && (int)$_FILES['file']['error'] !== UPLOAD_ERR_NO_FILE) ? store_upload($_FILES['file']) : null;
  if ($text === '' && !$file && !($old && $old['file_stored'])) fail('Bitte einen Text eingeben oder eine Datei anhängen.');
  if ($file && $old && $old['file_stored']) @unlink(DATA_DIR . '/files/' . basename($old['file_stored']));
  $fn = $file ? $file[0] : ($old['file_name'] ?? null); $fs = $file ? $file[1] : ($old['file_size'] ?? null); $fst = $file ? $file[2] : ($old['file_stored'] ?? null);
  if (!empty($_POST['removeFile']) && !$file && $old && $old['file_stored']) { @unlink(DATA_DIR . '/files/' . basename($old['file_stored'])); $fn = $fs = $fst = null; if ($text === '') fail('Bitte einen Text eingeben oder eine Datei anhängen.'); }
  q('INSERT OR REPLACE INTO submissions (id, assignment_id, student_id, text, file_name, file_size, file_stored, submitted_at, feedback, feedback_by, feedback_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
    [$old['id'] ?? nid(), $a['id'], $u['id'], $text, $fn, $fs, $fst, now_iso(), $old['feedback'] ?? '', $old['feedback_by'] ?? null, $old['feedback_at'] ?? null]);
  out();
}
case 'feedback_save': {
  $u = need('teams_post');
  $sb = q1('SELECT s.*, a.team_id FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE s.id = ?', [s($in, 'id', 32)]);
  if (!$sb) fail('Abgabe nicht gefunden.', 404);
  need_team_access($u, $sb['team_id']);
  q('UPDATE submissions SET feedback = ?, feedback_by = ?, feedback_at = ? WHERE id = ?', [s($in, 'feedback', 3000), $u['id'], now_iso(), $sb['id']]);
  out();
}
case 'grades_bulk': {
  $u = need('grades_edit');
  $kind = s($in, 'kind', 10) === 'praxis' ? 'praxis' : 'noten';
  $key = s($in, 'key', 80, $kind === 'praxis' ? 'Einsatzbereich' : 'Fach');
  $type = s($in, 'type', 60, 'Art'); $date = d($in, 'date', 'Datum');
  $ks = $kind === 'noten' ? (int)($in['ks'] ?? 0) : 0; if ($ks < 0 || $ks > 30) fail('Ungültiger Kompetenzschwerpunkt.');
  $w = (float)($in['weight'] ?? 1); if (!in_array($w, [0.5, 1.0, 2.0, 3.0], true)) $w = 1.0;
  $rows = is_array($in['rows'] ?? null) ? $in['rows'] : [];
  $n = 0;
  db()->beginTransaction();
  foreach ($rows as $r) {
    if (!is_array($r) || !is_numeric($r['value'] ?? null)) continue;
    $val = round((float)$r['value'], 1); if ($val < 1 || $val > 6) fail('Alle Noten müssen zwischen 1,0 und 6,0 liegen.');
    $st = student_or_fail(s($r, 'studentId', 32));
    q('INSERT INTO grades (id, kind, student_id, gkey, type, value, weight, date, comment, assessor, by_id, updated, ks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [nid(), $kind, $st['id'], $key, $type, $val, $w, $date, s($r, 'comment', 500), $kind === 'praxis' ? s($in, 'assessor', 80) : '', $u['id'], now_iso(), $ks]);
    $n++;
  }
  if (!$n) fail('Bitte mindestens eine Note eintragen.');
  db()->commit();
  out(['saved' => $n]);
}
case 'msg_create': {
  $u = need_login();
  $t = need_team_access($u, s($in, 'teamId', 32));
  q('INSERT INTO team_msgs (id, team_id, author_id, text, date) VALUES (?,?,?,?,?)', [nid(), $t['id'], $u['id'], s($in, 'text', 4000, 'Nachricht'), now_iso()]);
  out();
}
case 'seen': {
  $u = need_login();
  $t = need_team_access($u, s($in, 'teamId', 32));
  q('INSERT OR REPLACE INTO seen (user_id, team_id, at) VALUES (?,?,?)', [$u['id'], $t['id'], now_iso()]);
  out();
}

/* ===== Dateien ===== */
case 'upload': {
  $u = need_login();
  if (empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) fail('Die Datei ist zu groß für die Servereinstellungen des Hosters (post_max_size = ' . ini_get('post_max_size') . ').', 413);
  $t = need_team_access($u, s($_POST, 'teamId', 32));
  $folder = folder_in_team(s($_POST, 'folderId', 32), $t['id']);
  @set_time_limit(0);
  $f = $_FILES['files'] ?? null;
  if (!$f) fail('Keine Datei empfangen.');
  $names = (array)$f['name']; $tmps = (array)$f['tmp_name']; $errs = (array)$f['error']; $sizes = (array)$f['size'];
  $saved = 0; $errors = [];
  foreach ($names as $i => $orig) {
    $name = cut(trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', basename((string)$orig)) ?? ''), 200) ?: 'datei';
    if ((int)$errs[$i] === UPLOAD_ERR_INI_SIZE || (int)$errs[$i] === UPLOAD_ERR_FORM_SIZE) { $errors[] = "„{$name}“ ist zu groß (Serverlimit)."; continue; }
    if ((int)$errs[$i] !== UPLOAD_ERR_OK) { $errors[] = "„{$name}“ konnte nicht hochgeladen werden."; continue; }
    if ((int)$sizes[$i] > MAX_UPLOAD_MB * 1048576) { $errors[] = "„{$name}“ ist größer als " . MAX_UPLOAD_MB . ' MB.'; continue; }
    $stored = bin2hex(random_bytes(16));
    if (!move_uploaded_file($tmps[$i], DATA_DIR . '/files/' . $stored)) { $errors[] = "„{$name}“ konnte nicht gespeichert werden."; continue; }
    $mime = 'application/octet-stream';
    if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, DATA_DIR . '/files/' . $stored) ?: $mime; finfo_close($fi); }
    q('INSERT INTO files (id, team_id, folder_id, uploader_id, name, size, mime, stored, date) VALUES (?,?,?,?,?,?,?,?,?)', [nid(), $t['id'], $folder ? $folder['id'] : null, $u['id'], $name, (int)$sizes[$i], $mime, $stored, now_iso()]);
    $saved++;
  }
  out(['saved' => $saved, 'errors' => $errors]);
}
case 'file': {
  $u = need_login();
  $f = q1('SELECT * FROM files WHERE id = ?', [(string)($_GET['id'] ?? '')]);
  if (!$f) fail('Datei nicht gefunden.', 404);
  need_team_access($u, $f['team_id']);
  $path = DATA_DIR . '/files/' . basename($f['stored']);
  if (!is_file($path)) fail('Die Datei fehlt auf dem Server.', 404);
  $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $f['name']);
  $pv = !empty($_GET['inline']) ? preview_type($f['name'], (string)$f['mime']) : '';
  if ($pv !== '') { serve_inline($path, $pv, $f['name']); exit; }
  header('Content-Type: application/octet-stream');
  header('Content-Length: ' . filesize($path));
  header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($f['name']));
  @set_time_limit(0);
  while (ob_get_level()) ob_end_clean();
  readfile($path);
  exit;
}
case 'folder_save': {
  $u = need_login();
  $id = s($in, 'id', 32);
  $name = s($in, 'name', 80, 'Ordnername');
  if ($id !== '') {
    $f = q1('SELECT * FROM folders WHERE id = ?', [$id]); if (!$f) fail('Ordner nicht gefunden.', 404);
    $t = need_team_access($u, $f['team_id']);
    if ($f['created_by'] !== $u['id'] && !can_manage_team($u, $t)) fail('Nur wer den Ordner erstellt hat oder das Team verwaltet, kann ihn umbenennen.', 403);
    q('UPDATE folders SET name = ? WHERE id = ?', [$name, $id]);
  } else {
    $t = need_team_access($u, s($in, 'teamId', 32));
    $parent = folder_in_team(s($in, 'parentId', 32), $t['id']);
    $id = nid();
    q('INSERT INTO folders (id, team_id, parent_id, name, created_by, created) VALUES (?,?,?,?,?,?)', [$id, $t['id'], $parent ? $parent['id'] : null, $name, $u['id'], now_iso()]);
  }
  out(['id' => $id]);
}
case 'folder_delete': {
  $u = need_login();
  $f = q1('SELECT * FROM folders WHERE id = ?', [s($in, 'id', 32)]); if (!$f) fail('Ordner nicht gefunden.', 404);
  $t = need_team_access($u, $f['team_id']);
  $ids = folder_tree_ids($f['id']);
  $nFiles = (int)q1('SELECT COUNT(*) c FROM files WHERE folder_id IN (' . inq($ids) . ')', $ids)['c'];
  if (!can_manage_team($u, $t)) {
    if ($f['created_by'] !== $u['id']) fail('Dafür fehlt dir die Berechtigung.', 403);
    if ($nFiles > 0 || count($ids) > 1) fail('Der Ordner ist nicht leer. Nur die Teamleitung kann Ordner mit Inhalt löschen.', 403);
  }
  foreach (qcol('SELECT stored FROM files WHERE folder_id IN (' . inq($ids) . ')', $ids) as $st) @unlink(DATA_DIR . '/files/' . basename($st));
  q('DELETE FROM files WHERE folder_id IN (' . inq($ids) . ')', $ids);
  q('DELETE FROM folders WHERE id IN (' . inq($ids) . ')', $ids);
  out();
}
case 'file_move': {
  $u = need_login();
  $f = q1('SELECT * FROM files WHERE id = ?', [s($in, 'id', 32)]); if (!$f) fail('Datei nicht gefunden.', 404);
  $t = need_team_access($u, $f['team_id']);
  if ($f['uploader_id'] !== $u['id'] && !can_manage_team($u, $t)) fail('Dafür fehlt dir die Berechtigung.', 403);
  $target = folder_in_team(s($in, 'folderId', 32), $t['id']);
  q('UPDATE files SET folder_id = ? WHERE id = ?', [$target ? $target['id'] : null, $f['id']]);
  out();
}
case 'files_move': {
  $u = need_login(); $ids = array_slice(array_values(array_filter(array_map('strval', is_array($in['ids'] ?? null) ? $in['ids'] : []))), 0, 500); if (!$ids) fail('Keine Dateien ausgewählt.');
  $moved = 0; $denied = 0; $team = null; $target = null;
  foreach ($ids as $fid) {
    $f = q1('SELECT * FROM files WHERE id = ?', [cut($fid, 32)]); if (!$f) continue;
    if ($team === null) { $team = need_team_access($u, $f['team_id']); $target = folder_in_team(s($in, 'folderId', 32), $team['id']); }
    if ($f['team_id'] !== $team['id']) continue;
    if ($f['uploader_id'] !== $u['id'] && !can_manage_team($u, $team)) { $denied++; continue; }
    q('UPDATE files SET folder_id = ? WHERE id = ?', [$target ? $target['id'] : null, $f['id']]); $moved++;
  }
  out(['moved' => $moved, 'denied' => $denied]);
}
case 'sub_file': {
  $u = need_login();
  $sb = q1('SELECT s.*, a.team_id FROM submissions s JOIN assignments a ON a.id = s.assignment_id WHERE s.id = ?', [(string)($_GET['id'] ?? '')]);
  if (!$sb || !$sb['file_stored']) fail('Datei nicht gefunden.', 404);
  if ($sb['student_id'] !== $u['id']) { if ($u['role'] === 'schueler') fail('Dafür fehlt dir die Berechtigung.', 403); need_team_access($u, $sb['team_id']); }
  send_file(DATA_DIR . '/files/' . basename($sb['file_stored']), $sb['file_name']);
}
case 'file_delete': {
  $u = need_login();
  $f = q1('SELECT * FROM files WHERE id = ?', [s($in, 'id', 32)]);
  if (!$f) fail('Datei nicht gefunden.', 404);
  $t = need_team_access($u, $f['team_id']);
  if ($f['uploader_id'] !== $u['id'] && !can_manage_team($u, $t)) fail('Dafür fehlt dir die Berechtigung.', 403);
  @unlink(DATA_DIR . '/files/' . basename($f['stored']));
  q('DELETE FROM files WHERE id = ?', [$f['id']]);
  out();
}

/* ===== Private Nachrichten ===== */
case 'dm_send': {
  $u = need_login();
  $to = s($in, 'to', 32);
  if ($to === $u['id'] || !q1('SELECT 1 FROM users WHERE id = ? AND active = 1', [$to])) fail('Empfänger*in nicht gefunden.');
  q('INSERT INTO dms (id, from_id, to_id, text, date, read) VALUES (?,?,?,?,?,0)', [nid(), $u['id'], $to, s($in, 'text', 4000, 'Nachricht'), now_iso()]);
  out();
}
case 'dm_read': { $u = need_login(); q('UPDATE dms SET read = 1, read_at = ? WHERE to_id = ? AND from_id = ? AND read = 0', [now_iso(), $u['id'], s($in, 'with', 32)]); out(); }

/* ===== Benutzerverwaltung ===== */
case 'user_save': {
  $me = need('users_manage');
  $id = s($in, 'id', 32);
  $name = s($in, 'name', 80, 'Name');
  $username = strtolower(s($in, 'username', 40, 'Benutzername'));
  if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) fail('Benutzername: mind. 3 Zeichen, nur a–z, 0–9, Punkt, Binde- und Unterstrich.');
  $role = s($in, 'role', 20); if (!isset(ROLE_DEFAULTS[$role])) fail('Ungültige Rolle.');
  if (pm() && $role === 'lehrer' && !q1("SELECT 1 FROM users WHERE id = ? AND role = 'lehrer'", [s($in, 'id', 32)])) fail('Im Modus „Persönliche Übersicht“ gibt es keine Lehrkraft-Konten.');
  $active = !empty($in['active']);
  $email = s($in, 'email', 120); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige E-Mail-Adresse angeben.');
  $pin = is_array($in['perms'] ?? null) ? $in['perms'] : []; $perms = []; foreach (PERMS as $p) $perms[$p] = !empty($pin[$p]);
  $funcs = array_values(array_intersect(array_map('strval', is_array($in['funcs'] ?? null) ? $in['funcs'] : []), USER_FUNCS));
  if (in_array('ks', $funcs, true)) $perms['teams_post'] = true;
  if (in_array('kasse', $funcs, true)) $perms['cash_manage'] = true;
  if (q1('SELECT 1 FROM users WHERE username = ? AND id <> ?', [$username, $id])) fail('Dieser Benutzername ist bereits vergeben.');
  db()->beginTransaction();
  if ($id !== '') {
    $old = q1('SELECT * FROM users WHERE id = ?', [$id]); if (!$old) fail('Benutzer nicht gefunden.', 404);
    if ($id === $me['id'] && !$active) fail('Du kannst dein eigenes Konto nicht deaktivieren.');
    if ($id === $me['id'] && !in_array($role, ['admin', 'developer'], true) && !$perms['users_manage']) fail('Du kannst dir die Benutzerverwaltung nicht selbst entziehen.');
    if ($old['role'] === 'admin' && ($role !== 'admin' || !$active) && active_admins($id) === 0) fail('Es muss mindestens ein aktives Verwaltungskonto geben.');
    q('UPDATE users SET name = ?, username = ?, role = ?, perms = ?, active = ?, email = ?, funcs = ? WHERE id = ?', [$name, $username, $role, json_encode($perms), $active ? 1 : 0, $email, json_encode($funcs), $id]);
    if (!$active) q('DELETE FROM sessions WHERE user_id = ?', [$id]);
  } else {
    $pw = (string)($in['password'] ?? '');
    if (!pw_ok($pw)) fail('Das Passwort muss mind. 8 Zeichen sowie Buchstaben und Ziffern enthalten.');
    $id = nid();
    q('INSERT INTO users (id, username, name, role, pw_hash, perms, active, created, email, funcs) VALUES (?,?,?,?,?,?,?,?,?,?)',
      [$id, $username, $name, $role, password_hash($pw, PASSWORD_DEFAULT), json_encode($perms), $active ? 1 : 0, now_iso(), $email, json_encode($funcs)]);
  }
  $teams = array_values(array_filter(array_map('strval', is_array($in['teams'] ?? null) ? $in['teams'] : [])));
  q('DELETE FROM team_members WHERE user_id = ?', [$id]);
  foreach ($teams as $t) if (q1('SELECT 1 FROM teams WHERE id = ?', [$t])) q('INSERT OR IGNORE INTO team_members (team_id, user_id) VALUES (?,?)', [$t, $id]);
  q('DELETE FROM team_members WHERE user_id = ? AND team_id IN (SELECT id FROM teams WHERE parent_id IS NOT NULL AND parent_id NOT IN (SELECT team_id FROM team_members WHERE user_id = ?))', [$id, $id]);
  db()->commit();
  out(['id' => $id]);
}
case 'user_delete': {
  $me = need('users_manage');
  $id = s($in, 'id', 32);
  if ($id === $me['id']) fail('Du kannst dein eigenes Konto nicht löschen.');
  $r = q1('SELECT * FROM users WHERE id = ?', [$id]); if (!$r) fail('Benutzer nicht gefunden.', 404);
  if ($r['role'] === 'admin' && active_admins($id) === 0) fail('Das letzte Verwaltungskonto kann nicht gelöscht werden.');
  foreach (sub_files_for('s.student_id = ?', [$id]) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  if (!empty($r['avatar'])) @unlink(DATA_DIR . '/files/' . basename($r['avatar']));
  foreach (qcol('SELECT stored FROM pimages WHERE student_id = ?', [$id]) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  foreach (qcol('SELECT stored FROM signatures WHERE student_id = ? AND stored IS NOT NULL', [$id]) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  foreach (qcol("SELECT stored FROM rfiles WHERE owner_kind = 'student' AND owner_id = ?", [$id]) as $f) @unlink(DATA_DIR . '/files/' . basename($f));
  q("DELETE FROM rfiles WHERE owner_kind = 'student' AND owner_id = ?", [$id]); q('DELETE FROM records WHERE owner = ?', [$id]);
  q('DELETE FROM users WHERE id = ?', [$id]);
  out();
}
case 'user_pw': {
  $me = need('users_manage');
  $id = s($in, 'id', 32);
  if (!q1('SELECT 1 FROM users WHERE id = ?', [$id])) fail('Benutzer nicht gefunden.', 404);
  $pw = (string)($in['password'] ?? '');
  if (!pw_ok($pw)) fail('Mind. 8 Zeichen, Buchstaben und Ziffern.');
  q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
  if ($id !== $me['id']) q('DELETE FROM sessions WHERE user_id = ?', [$id]);
  q('DELETE FROM pw_requests WHERE user_id = ?', [$id]);
  q('DELETE FROM login_attempts WHERE username = (SELECT username FROM users WHERE id = ?)', [$id]);
  out();
}
case 'req_delete': { need('users_manage'); q('DELETE FROM pw_requests WHERE id = ?', [s($in, 'id', 32)]); out(); }
case 'backup': {
  need('users_manage');
  $tmp = DATA_DIR . '/backup-' . bin2hex(random_bytes(6)) . '.sqlite';
  try { db()->exec('VACUUM INTO ' . db()->quote($tmp)); } catch (Throwable $e) { try { db()->exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (Throwable $e2) {} @copy(DATA_DIR . '/schulportal.sqlite', $tmp); }
  if (!is_file($tmp)) fail('Backup konnte nicht erstellt werden.', 500);
  if (is_dev(current_user())) { // Entwicklung: Backup ohne Noten und Fehlzeiten
    $bk = new PDO('sqlite:' . $tmp); $bk->exec('DELETE FROM grades; DELETE FROM absences; DELETE FROM pdocs; DELETE FROM practice_hours; DELETE FROM practice_pa; DELETE FROM signatures; DELETE FROM rfiles; DELETE FROM records WHERE kind IN (\'placement\', \'paplan\'); UPDATE users SET folder_meta = \'{}\'; VACUUM;'); $bk = null;
  }
  header('Content-Type: application/octet-stream');
  header('Content-Length: ' . filesize($tmp));
  header('Content-Disposition: attachment; filename="schulportal-backup-' . date('Y-m-d') . (is_dev(current_user()) ? '-ohne-noten' : '') . '.sqlite"');
  readfile($tmp);
  @unlink($tmp);
  exit;
}

default: fail('Unbekannte Aktion.', 404);
}
