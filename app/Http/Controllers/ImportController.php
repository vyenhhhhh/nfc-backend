<?php
//ImportController.php
namespace App\Http\Controllers;

use App\Services\Activity;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * Import interns from the coordinator's Excel list (admin and OJT coordinator).
 * The browser reads the Excel file and sends its rows here:
 *   1. preview -> every row is checked; nothing is saved
 *   2. import  -> the good rows become intern accounts; each intern gets a temporary password by email
 *                 and must set their own password on first sign-in
 * Placement can be blank (filled in later when the HTE is known).
 * HTE supervisor (name or email) links the intern to that supervisor's account; when it is blank and the
 * placement matches exactly one supervisor's HTE, the intern is linked to that supervisor.
 */
class ImportController extends Controller
{
    private const PROGRAMS = ['BSIT' => 'BSIT - 4', 'BSIS' => 'BSIS - 4', 'BSCS' => 'BSCS - 4'];
    private const MAX_ROWS = 500;

    private static function clean($v): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) ($v ?? '')));
    }

    // "BSIT", "bsit - 4", "BS Information Technology" -> "BSIT - 4"
    private static function program($v): ?string
    {
        $p = strtoupper(self::clean($v));
        if (preg_match('/BSIT|INFORMATION\s+TECH/', $p)) return self::PROGRAMS['BSIT'];
        if (preg_match('/BSIS|INFORMATION\s+SYS/', $p)) return self::PROGRAMS['BSIS'];
        if (preg_match('/BSCS|COMPUTER\s+SCI/', $p)) return self::PROGRAMS['BSCS'];
        return null;
    }

    // "1", "1st", "First Semester" -> "1st Semester"
    private static function semester($v): ?string
    {
        $s = strtolower(self::clean($v));
        if ($s === '') return null;
        if (preg_match('/^(1|1st|first)/', $s)) return '1st Semester';
        if (preg_match('/^(2|2nd|second)/', $s)) return '2nd Semester';
        return null;
    }

    private static function birthday($v): ?string
    {
        $b = self::clean($v);
        if ($b === '') return null;
        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y', 'd/m/Y', 'F j, Y', 'M j, Y', 'Y/m/d'] as $f) {
            try {
                $d = Carbon::createFromFormat($f, $b);
                if ($d && $d->format($f) === $b) return $d->toDateString();
            } catch (\Throwable $e) { /* try the next format */ }
        }
        try { return Carbon::parse($b)->toDateString(); } catch (\Throwable $e) { return null; }
    }

    private static function key($v): string
    {
        return mb_strtolower(self::clean($v));
    }

    /** Check every row. Returns [ [index, data (clean), errors[]], ... ] */
    private function check(array $rows): array
    {
        // the HTE supervisor accounts, to link each intern to theirs (by name or email, or by the placement)
        $sups = DB::table('users')->where('role', 'supervisor')->get(['id', 'name', 'email', 'placement']);
        $supByEmail = []; $supByName = []; $supByHte = [];
        foreach ($sups as $sp) {
            $supByEmail[self::key($sp->email)] = $sp;
            $supByName[self::key($sp->name)][] = $sp;
            if (self::clean($sp->placement) !== '') $supByHte[self::key($sp->placement)][] = $sp;
        }

        $emails = DB::table('users')->pluck('email')->map(fn ($e) => strtolower($e))->flip();
        $ids    = DB::table('users')->whereNotNull('student_id')->pluck('student_id')->map(fn ($e) => strtolower($e))->flip();
        $seenE = []; $seenI = [];
        $out = [];

        foreach (array_values($rows) as $i => $r) {
            $d = [
                'student_id'  => self::clean($r['student_id'] ?? ''),
                'last_name'   => self::clean($r['last_name'] ?? ''),
                'first_name'  => self::clean($r['first_name'] ?? ''),
                'middle_name' => self::clean($r['middle_name'] ?? ''),
                'name_extension' => self::clean($r['name_extension'] ?? ''),
                'email'       => strtolower(self::clean($r['email'] ?? '')),
                'program'     => self::program($r['program'] ?? ''),
                'semester'    => self::semester($r['semester'] ?? ''),
                'date_of_birth' => self::birthday($r['birthday'] ?? ''),
                'contact_number' => self::clean($r['contact_number'] ?? ''),
                'address'     => self::clean($r['address'] ?? ''),
                'placement'   => self::clean($r['placement'] ?? ''),
                'supervisor'  => self::clean($r['supervisor'] ?? ''),
                'supervisor_id' => null,
                'supervisor_name' => null,
                'emergency_contact_name'     => self::clean($r['emergency_contact_name'] ?? ''),
                'emergency_contact_relation' => self::clean($r['emergency_contact_relation'] ?? ''),
                'emergency_contact_number'   => self::clean($r['emergency_contact_number'] ?? ''),
                'emergency_contact_address'  => self::clean($r['emergency_contact_address'] ?? ''),
            ];
            $err = [];

            // the HTE supervisor: typed in (name or email), or found from the placement
            if ($d['supervisor'] !== '') {
                $k = self::key($d['supervisor']);
                $found = $supByEmail[$k] ?? null;
                if (!$found && isset($supByName[$k])) {
                    if (count($supByName[$k]) === 1) $found = $supByName[$k][0];
                    else $err[] = "Two or more supervisors are named \"{$d['supervisor']}\": use their email instead";
                }
                if ($found) {
                    $hte = self::clean($found->placement);
                    if ($d['placement'] !== '' && $hte !== '' && self::key($d['placement']) !== self::key($hte)) {
                        $err[] = "Placement doesn't match the supervisor's HTE ({$hte})";
                    } else {
                        $d['supervisor_id'] = (int) $found->id;
                        $d['supervisor_name'] = $found->name;
                        if ($d['placement'] === '' && $hte !== '') $d['placement'] = $hte;   // the intern's placement = the supervisor's HTE
                    }
                } elseif (!isset($supByName[$k])) {
                    $err[] = "No HTE supervisor account \"{$d['supervisor']}\" (add the supervisor first, or check the spelling)";
                }
            } elseif ($d['placement'] !== '' && count($supByHte[self::key($d['placement'])] ?? []) === 1) {
                $found = $supByHte[self::key($d['placement'])][0];
                $d['supervisor_id'] = (int) $found->id;
                $d['supervisor_name'] = $found->name;
                $d['placement'] = self::clean($found->placement);   // spelled the way the HTE is spelled
            }
            if ($d['student_id'] === '') $err[] = 'Student ID is missing';
            if ($d['last_name'] === '')  $err[] = 'Last name is missing';
            if ($d['first_name'] === '') $err[] = 'First name is missing';
            if ($d['email'] === '' || !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Email is missing or wrong';
            if (!$d['program'])  $err[] = 'Program must be BSIT, BSIS or BSCS';
            if (!$d['semester']) $err[] = 'Semester must be 1st or 2nd';
            if (!$d['date_of_birth']) $err[] = 'Birthday is missing or not a date';
            elseif ($d['date_of_birth'] >= Carbon::today()->toDateString()) $err[] = 'Birthday must be in the past';
            foreach (['last_name' => 100, 'first_name' => 100, 'middle_name' => 100, 'name_extension' => 20, 'student_id' => 50, 'contact_number' => 20, 'placement' => 150,
                      'address' => 255, 'emergency_contact_address' => 255,
                      'emergency_contact_name' => 150, 'emergency_contact_relation' => 60, 'emergency_contact_number' => 20] as $k => $max) {
                if (mb_strlen($d[$k]) > $max) $err[] = "Too long: {$k}";
            }

            $e = $d['email']; $s = strtolower($d['student_id']);
            $exists = ($e !== '' && isset($emails[$e])) || ($s !== '' && isset($ids[$s]));
            if ($e !== '' && isset($emails[$e])) $err[] = 'An account already uses this email';
            if ($s !== '' && isset($ids[$s]))    $err[] = 'An account already uses this student ID';
            if ($e !== '' && isset($seenE[$e]))  $err[] = 'Same email as row ' . ($seenE[$e] + 2);
            if ($s !== '' && isset($seenI[$s]))  $err[] = 'Same student ID as row ' . ($seenI[$s] + 2);
            if ($e !== '') $seenE[$e] = $seenE[$e] ?? $i;
            if ($s !== '') $seenI[$s] = $seenI[$s] ?? $i;

            $out[] = ['row' => $i + 2, 'data' => $d, 'errors' => $err, 'exists' => $exists];   // row 1 = the headings
        }
        return $out;
    }

    private function rows(Request $request): array
    {
        $request->validate(['rows' => 'required|array|min:1|max:' . self::MAX_ROWS]);
        return $request->input('rows');
    }

    // POST /api/admin/users/import/preview   { rows: [ {student_id, last_name, first_name, ...}, ... ] }
    public function preview(Request $request)
    {
        $checked = $this->check($this->rows($request));
        return response()->json([
            'rows'  => $checked,
            'ready' => count(array_filter($checked, fn ($x) => !$x['errors'])),
        ]);
    }

    private static function tempPassword(): string
    {
        $abc = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $p = '';
        for ($i = 0; $i < 10; $i++) $p .= $abc[random_int(0, strlen($abc) - 1)];
        return $p;
    }

    // POST /api/admin/users/import   { rows: [...], login_url }
    // Only rows without problems are created. Interns whose email could not be sent are listed with
    // their temporary password so the admin can give it to them in person.
    public function import(Request $request)
    {
        @set_time_limit(300);
        $rows     = $this->rows($request);
        $loginUrl = (string) $request->input('login_url', '');
        $auth     = $request->attributes->get('auth_user');
        $hasFlag  = \App\Services\SchemaCache::has('users', 'must_change_password');
        $hasMod   = \App\Services\SchemaCache::has('users', 'modality');
        $hasOut   = \App\Services\SchemaCache::has('users', 'output_required');
        $now      = Carbon::now('Asia/Manila');

        $created = []; $skipped = []; $noEmail = [];
        foreach ($this->check($rows) as $x) {
            if ($x['errors']) { $skipped[] = ['row' => $x['row'], 'name' => trim($x['data']['first_name'] . ' ' . $x['data']['last_name']), 'errors' => $x['errors']]; continue; }
            $d    = $x['data'];
            $pass = self::tempPassword();
            $name = trim(implode(' ', array_filter([$d['first_name'], $d['middle_name'], $d['last_name'], $d['name_extension']])));
            try {
                $id = DB::table('users')->insertGetId(array_merge([
                    'name' => $name, 'first_name' => $d['first_name'], 'middle_name' => $d['middle_name'] ?: null, 'last_name' => $d['last_name'], 'name_extension' => $d['name_extension'] ?: null,
                    'email' => $d['email'], 'student_id' => $d['student_id'], 'contact_number' => $d['contact_number'] ?: null,
                    'address' => $d['address'] ?: null, 'supervisor_id' => $d['supervisor_id'],
                    'date_of_birth' => $d['date_of_birth'], 'placement' => $d['placement'] ?: null,
                    'semester' => $d['semester'], 'program' => $d['program'], 'college' => 'CCIS',
                    'password' => Hash::make($pass), 'role' => 'intern',
                    'work_mode' => 'onsite', 'tracking_type' => 'hours', 'dtr_mode' => 'two',
                    'emergency_contact_name' => $d['emergency_contact_name'] ?: null,
                    'emergency_contact_relation' => $d['emergency_contact_relation'] ?: null,
                    'emergency_contact_number' => $d['emergency_contact_number'] ?: null,
                    'emergency_contact_address' => $d['emergency_contact_address'] ?: null,
                    'created_at' => $now, 'updated_at' => $now,
                ], $hasFlag ? ['must_change_password' => true] : []));
            } catch (\Throwable $e) {
                $skipped[] = ['row' => $x['row'], 'name' => $name, 'errors' => ['Could not be saved: ' . $e->getMessage()]];
                continue;
            }
            $created[] = $id;

            // like adding one intern by hand: follow the HTE's modality and its system output presentation rule
            try {
                $more = [];
                if ($hasMod) {
                    $mod = \App\Services\HteModality::forIntern((object) ['supervisor_id' => $d['supervisor_id'], 'placement' => $d['placement'] ?: null]) ?: 'onsite';
                    $more['modality'] = $mod;
                    $more['scope'] = 'local';
                    $more['work_mode'] = $mod === 'virtual' ? 'offsite' : 'onsite';
                    if (\App\Services\HteModality::ready()) $more['modality_custom'] = false;
                }
                if ($hasOut) {
                    $flag = $d['supervisor_id'] ? DB::table('users')->where('id', $d['supervisor_id'])->value('output_required') : null;
                    $more['output_required'] = $flag === null ? true : (bool) $flag;
                }
                if ($more) DB::table('users')->where('id', $id)->update($more);
            } catch (\Throwable $e) { Log::warning('Import: HTE settings for ' . $d['email'] . ': ' . $e->getMessage()); }

            // without a real mail server (MAIL_MAILER=log), nothing reaches the intern: show the password instead
            if (in_array(config('mail.default'), ['log', 'array'], true)) {
                $noEmail[] = ['name' => $name, 'email' => $d['email'], 'student_id' => $d['student_id'], 'password' => $pass];
                continue;
            }
            try {
                Mail::raw(
                    "Hello {$d['first_name']},\n\n"
                    . "Your CSU CCIS OJT account has been created.\n\n"
                    . "    Email:              {$d['email']}\n"
                    . "    Temporary password: {$pass}\n\n"
                    . ($loginUrl ? "Sign in here: {$loginUrl}\n\n" : '')
                    . "You will be asked to set your own password the first time you sign in.\n"
                    . "Do not share this password with anyone.\n\nCSU CCIS OJT",
                    function ($m) use ($d) { $m->to($d['email'])->subject('Your CSU CCIS OJT account'); }
                );
            } catch (\Throwable $e) {
                Log::error('Import welcome email failed for ' . $d['email'] . ': ' . $e->getMessage());
                $noEmail[] = ['name' => $name, 'email' => $d['email'], 'student_id' => $d['student_id'], 'password' => $pass];
            }
        }

        Activity::record($auth, 'Imported interns from Excel', count($created) . ' created · ' . count($skipped) . ' skipped', $request);

        return response()->json([
            'message'  => count($created) . ' intern account' . (count($created) === 1 ? '' : 's') . ' created.'
                . ($skipped ? ' ' . count($skipped) . ' row' . (count($skipped) === 1 ? ' was' : 's were') . ' skipped.' : ''),
            'created'  => count($created),
            'skipped'  => $skipped,
            'no_email' => $noEmail,   // give these temporary passwords in person
        ]);
    }
}