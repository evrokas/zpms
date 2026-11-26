<?php

// extend YAML generated classes to add some functionality

class usersClassEx extends usersClass {
    static function getUser( $uname, $upass ) {

        $sql = "SELECT * FROM users WHERE uname=:uname AND upass=:upass";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":uname", $uname, PDO::PARAM_STR);
        $st->bindValue(":upass", $upass, PDO::PARAM_STR);
        $st->execute();
        $row = $st->fetch();

        if($row) {
            $rclass = new usersClass( "users");
            $rclass->loadFields( $row );
            return $rclass;
        } else return (null);
    }

    static function getUserAccount( $uname ) {
        $sql = "SELECT * FROM users WHERE uname=:uname";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":uname", $uname, PDO::PARAM_STR);
        $st->execute();
        $row = $st->fetch();

        if($row) {
            $rclass = new usersClass( "users");
            $rclass->loadFields( $row );
            return $rclass;
        } else return (null);

    }

}

// Resolves the account's real Όνομα (users.name) for the topbar's
// userblock -- see web/templates/modules/userblock.zetem, which
// overrides zeusfw core's own core/templates/modules/userblock.zetem
// purely at this app's template layer (same filename, scanned after
// core's per config/settings.info.yaml's templates: list, so it wins --
// no zeusfw core file was touched for this, and every other app on the
// framework keeps the bare-username block it always had). Falls back to
// the bare username itself when the account can't be found or has no
// name on file, so the block never renders blank.
function zpms_userblock_display_name(string $uname): string {
    $account = usersClassEx::getUserAccount($uname);
    if ($account && trim((string)$account->getname()) !== '') {
        return $account->getname();
    }
    return $uname;
}

class patientsClassEx extends patientsClass {
    
    static function sgetByGuid($aguid) {
        $sql = "SELECT * FROM patients WHERE guid=:guid";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":guid", $aguid, PDO::PARAM_STR);
        $st->execute();
        $row = $st->fetch();

        if($row) {
            $rclass = new patientsClass();
            $rclass->loadFields( $row );
            return $rclass;
        } else return (null);
    }
    
    static function search($aterm, $ascope = array(), $excludeDeleted = false, $limit = null) {
        $aterm = trim($aterm);
        $aterm = str_replace(['  '], [' '], $aterm);
        $terms = explode(' ', $aterm);
        if(!count($terms))return null;

        // so seearch for words in array
        // build string
        $srch = implode('% ', $terms);
        $srch .= '%';
        $srch2 = '% '.$srch;

        if(count($ascope) == 0)
            $ascope = ['pname', 'pamka', 'ptel'];

        // error_log("\nSearch string: ".iconv('utf-8', 'iso-8859-7',$srch) ."\n");
        $req = array();
        foreach($ascope as $scope) {
            $req[] = "($scope LIKE :term) OR ($scope LIKE :term2)";
        }

        $reqs = implode(' OR ', $req);

        // OR-group parenthesised so it cannot swallow the deleted test
        // (without it, "a OR b OR c AND deleted IS NULL" let deleted patients
        // through on every column but the last).
        $sql = "SELECT * FROM patients WHERE (" . $reqs . ")";
        if ($excludeDeleted) {
            $sql .= " AND deleted IS NULL";
        }
        if ($limit !== null) {
            $sql .= " LIMIT :limit";
        }
        /* (pname LIKE :term) OR (pname LIKE :term2)"; */
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":term", $srch, PDO::PARAM_STR);
        $st->bindValue(":term2", $srch2, PDO::PARAM_STR);
        if ($limit !== null) {
            $st->bindValue(":limit", (int)$limit, PDO::PARAM_INT);
        }
        $st->execute();

        $list = array();
        while( $row = $st->fetch() ) {
            $rclass = new patientsClass();
            $rclass->loadFields( $row );
            $list[] = $rclass;
        }

        return ($list);
    }

    /**
     * Resolves a pending phone booking (name/AMKA/phone, all free text --
     * see pending_appointments.yaml) to at most one existing patients row,
     * for pending_appointment_convert()/_post() in web/index.php: "the
     * patient showed up, does a record for them already exist, or do we
     * create one." Checked in this order -- name first, then AMKA, then
     * phone, stopping at the first that resolves -- because a name typo
     * is the most likely disagreement between what was scribbled down
     * during the phone call and what's actually on file, while a shared
     * AMKA/phone is a much stronger signal once name doesn't match at
     * all (e.g. a maiden name vs. married name, or a name spelled two
     * different ways across two calls).
     *
     * Deliberately exact-match, not the fuzzy substring search()
     * above -- this decides whether to silently attach a new appointment
     * to somebody else's record, so a loose match here would be a real
     * data-integrity risk, not just a noisier suggestion list. And
     * deliberately refuses to guess when a check finds more than one row
     * (two patients sharing a name, or two rows with the same phone
     * number) -- every ambiguous case falls through to the next check,
     * and if none resolve uniquely, returns null so the caller creates a
     * new patient record rather than attaching to the wrong one.
     *
     * An empty AMKA/phone is never matched against -- patients.pamka/ptel
     * left blank on file would otherwise all "match" a pending booking
     * that also has no AMKA/phone, which is not a real signal of anything.
     */
    static function findMatchingPatient(string $name, ?string $amka, ?string $phone): ?patientsClass {
        $name = trim($name);
        $amka = trim((string)$amka);
        $phone = trim((string)$phone);

        if ($name !== '') {
            $match = self::findUniqueMatchByColumn('pname', $name, true);
            if ($match) return $match;
        }
        if ($amka !== '') {
            $match = self::findUniqueMatchByColumn('pamka', $amka, false);
            if ($match) return $match;
        }
        if ($phone !== '') {
            $match = self::findUniqueMatchByColumn('ptel', $phone, false);
            if ($match) return $match;
        }
        return null;
    }

    /**
     * $column is always one of the three hardcoded literals passed by
     * findMatchingPatient() above, never request data, so interpolating
     * it directly into the SQL is safe -- same convention as this app's
     * other internal-literal-column call sites (e.g.
     * getPatientsByLastAppointment()'s $order below).
     */
    private static function findUniqueMatchByColumn(string $column, string $value, bool $caseInsensitive): ?patientsClass {
        $comparison = $caseInsensitive ? "LOWER($column) = LOWER(:value)" : "$column = :value";
        $sql = "SELECT * FROM patients WHERE ($comparison) AND deleted IS NULL LIMIT 2";
        $st = dbConnection::getConnection()->prepare($sql);
        $st->bindValue(':value', $value, PDO::PARAM_STR);
        $st->execute();
        $rows = $st->fetchAll();

        if (count($rows) !== 1) {
            // Zero matches, or more than one -- ambiguous either way is
            // "don't guess", not "pick the first one".
            return null;
        }

        $rclass = new patientsClass();
        $rclass->loadFields($rows[0]);
        return $rclass;
    }

    /** Lower case, no accents, final sigma as sigma: "Πολύμερος" -> "πολυμεροσ". */
    static function foldName(string $s): string {
        $s = mb_strtolower(trim($s));
        if (class_exists('Normalizer')) {
            $n = Normalizer::normalize($s, Normalizer::FORM_D);
            if ($n !== false) $s = preg_replace('/\p{Mn}+/u', '', $n);
        }
        return str_replace('ς', 'σ', $s);
    }

    /** The folded words of a name, letters only, at least 3 characters. */
    static function nameWords(string $s): array {
        $words = preg_split('/[^\p{L}]+/u', self::foldName($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter($words, fn($w) => mb_strlen($w) >= 3));
    }

    /** Edit distance between two words, by character (not byte). */
    private static function wordDistance(string $a, string $b): int {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $prev = range(0, count($b));
        foreach ($a as $i => $ca) {
            $cur = [$i + 1];
            foreach ($b as $j => $cb) {
                $cur[] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($ca === $cb ? 0 : 1));
            }
            $prev = $cur;
        }
        return end($prev);
    }

    private static function digits(?string $s): string {
        return preg_replace('/\D+/', '', (string)$s);
    }

    /**
     * Existing patients who may be the person of a pending booking, for the
     * "create patient record" page (pending_appointment_convert() in
     * web/index.php), best first. Unlike findMatchingPatient() this is meant
     * to be *shown* to the doctor, who confirms (or says "new patient"), so
     * it casts a wider net:
     *   same AMKA (100), same full name in any word order (90), same phone
     *   number by its digits (60), and a rare word of the name -- in at most
     *   3 patients' names, so a surname rather than "Νικόλαος" -- equal or
     *   one typo away (40 each).
     * Case and accents never matter. Deleted patients are never returned.
     * Each entry: id, guid, name, amka, phone, email, dob (d-m-Y or ''), age,
     * last (['date', 'place', 'is_operation'] or null), appointments (count),
     * reasons (amka|name|phone|similar_name), score, strong (AMKA or full name).
     */
    static function findConversionCandidates(string $name, ?string $amka, ?string $phone, int $limit = 5): array {
        $db = dbConnection::getConnection();
        $rows = $db->query("SELECT id, guid, pname, pamka, ptel, pemail, pdob FROM patients WHERE deleted IS NULL")->fetchAll(PDO::FETCH_ASSOC);

        $amka = self::digits($amka);
        $phone = substr(self::digits($phone), -10);
        $want = self::nameWords($name);
        $wantSorted = $want;
        sort($wantSorted);

        // How many patients carry each name word: a word in many names is a
        // first name and says little on its own.
        $df = [];
        $words = [];
        foreach ($rows as $i => $r) {
            $words[$i] = array_values(array_unique(self::nameWords((string)$r['pname'])));
            foreach ($words[$i] as $w) $df[$w] = ($df[$w] ?? 0) + 1;
        }

        $found = [];
        foreach ($rows as $i => $r) {
            $score = 0;
            $reasons = [];
            if (strlen($amka) >= 9 && self::digits($r['pamka']) === $amka) {
                $score += 100; $reasons[] = 'amka';
            }
            $have = $words[$i];
            $haveSorted = $have;
            sort($haveSorted);
            if ($want && $haveSorted === $wantSorted) {
                $score += 90; $reasons[] = 'name';
            } elseif ($want) {
                $similar = 0;
                foreach ($want as $w) {
                    foreach ($have as $h) {
                        if (($df[$h] ?? 0) > 3) continue;
                        if ($w === $h || (mb_strlen($w) >= 5 && mb_strlen($h) >= 5 && self::wordDistance($w, $h) <= 1)) {
                            $similar++;
                            break;
                        }
                    }
                }
                if ($similar > 0) { $score += 40 * $similar; $reasons[] = 'similar_name'; }
            }
            if (strlen($phone) >= 8 && substr(self::digits($r['ptel']), -10) === $phone) {
                $score += 60; $reasons[] = 'phone';
            }
            if ($score > 0) $found[] = ['row' => $r, 'score' => $score, 'reasons' => $reasons];
        }

        usort($found, fn($a, $b) => [$b['score'], $a['row']['pname']] <=> [$a['score'], $b['row']['pname']]);
        $found = array_slice($found, 0, $limit);
        if (!$found) return [];

        // Last appointment and number of appointments, to recognise the person.
        $guids = array_map(fn($f) => $f['row']['guid'], $found);
        $in = implode(',', array_fill(0, count($guids), '?'));
        $st = $db->prepare("SELECT pguid, adate, aplace, atype, COUNT(*) OVER (PARTITION BY pguid) AS n,
                                   ROW_NUMBER() OVER (PARTITION BY pguid ORDER BY adate DESC, id DESC) AS rn
                            FROM appointments WHERE deleted IS NULL AND pguid IN ($in)");
        $st->execute($guids);
        $last = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if ((int)$a['rn'] === 1) $last[$a['pguid']] = $a;
        }

        $out = [];
        foreach ($found as $f) {
            $r = $f['row'];
            $dob = $r['pdob'] ? date_create((string)$r['pdob']) : false;
            $now = new DateTime('now');
            // Records made from a booking get "now" as their date of birth
            // (pending_appointment_convert_post()); under a year old = unknown.
            $validDob = $dob && $dob < $now && (int)$dob->format('Y') > 1900 && $dob->diff($now)->y >= 1;
            $a = $last[$r['guid']] ?? null;
            $out[] = [
                'id' => (int)$r['id'],
                'guid' => (string)$r['guid'],
                'name' => trim((string)$r['pname']),
                'amka' => (string)$r['pamka'],
                'phone' => (string)$r['ptel'],
                'email' => (string)$r['pemail'],
                'dob' => $validDob ? $dob->format('d-m-Y') : '',
                'age' => $validDob ? $dob->diff($now)->y : null,
                'last' => $a ? ['date' => date('d-m-Y', strtotime($a['adate'])), 'place' => (string)$a['aplace'], 'is_operation' => $a['atype'] === 'operation'] : null,
                'appointments' => $a ? (int)$a['n'] : 0,
                'reasons' => $f['reasons'],
                'score' => $f['score'],
                'strong' => in_array('amka', $f['reasons'], true) || in_array('name', $f['reasons'], true),
            ];
        }
        return $out;
    }

    static function getPatientsByLastAppointment($order) {
        // Concatenated directly into the SQL string below (ORDER BY takes
        // no bind parameter in any DB driver) -- the one caller today
        // (web/index.php's patients_list()) already restricts $order to
        // '0'/'1' before calling this, but that's the caller's own
        // decision, not something this function can rely on. Defaulting
        // any unrecognized value to a fixed, safe direction closes that
        // gap for any future caller that doesn't pre-validate.
        switch($order) {
            case '0': $order = "DESC"; break;
            case '1': $order = "ASC"; break;
            default: $order = "ASC";
        }


        // sql statement extracted from ChatGPT (!!)
        // sorts the patient list in descending order, according to last appointment
/*         $sql = "SELECT pat.*, app.adate FROM patients pat 
            LEFT JOIN ( 
                SELECT pguid, adate, ROW_NUMBER() OVER (PARTITION BY pguid ORDER BY adate DESC) 
                    as rn FROM appointments ) app 
                ON pat.guid = app.pguid AND app.rn = 1 
                ORDER BY app.adate " . $order;  
 */
        // previous query, puts all patients with no appointment at end,
        // so the following improved query, sorts the patient list in descending order, according to
        // last appointment if it exists, otherwise it uses the date the patient record is created
        $sql = "SELECT
                    pat.*,
                    app.adate,  -- Assuming you have a patient name or other details in Table A
                    COALESCE(app.adate, pat.cdate) AS order_date,  -- Use appointment_date if available, otherwise cdate
                    app.adate,
                    pat.cdate
                FROM
                    patients pat
                LEFT JOIN
                    (
                        SELECT
                            pguid, adate,
                            ROW_NUMBER() OVER (PARTITION BY pguid ORDER BY adate DESC) AS rn
                        FROM
                            appointments
                    ) app ON pat.guid = app.pguid AND app.rn = 1
                WHERE
                    pat.deleted IS NULL
                ORDER BY
                    order_date " . $order; /* DESC"; */


        // $sql = "SELECT * FROM patients;";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->execute();

        $list = array();

        while( $row = $st->fetch() ) {
            $rclass = new patientsClass( "patients" );
            $rclass->loadFields( $row );
            $list[] = ['p'=>$rclass, 'a'=>$row['adate'] ];
        }

        return ($list);
    }

    static function getPatientsByName($order = 'ASC') {
        // See getPatientsByLastAppointment()'s comment above -- same
        // defense-in-depth reasoning applies here.
        switch($order) {
            case '0': $order = "DESC"; break;
            case '1': $order = "ASC"; break;
            default: $order = "ASC";
        }

        // sql statement extracted from ChatGPT (!!)
        $sql = "SELECT * FROM patients WHERE deleted IS NULL ORDER BY pname " . $order;
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->execute();

        $list = array();

        while( $row = $st->fetch() ) {
            $rclass = new patientsClass( "patients" );
            $rclass->loadFields( $row );
            $list[] = ['p'=>$rclass, 'a'=>$row['adate'] ];
        }

        return ($list);
    }

    /**
     * One page of the patients list (/patients), already filtered, sorted and
     * cut to size by the database.
     *
     * $opts (every key optional, every value checked here -- none of it is
     * trusted as SQL, the sort column/direction are picked from fixed lists):
     *   q         free text, matched like search() does: each word is a
     *             prefix of a word in the name, AMKA or telephone
     *   area      only patients whose latest appointment is in this place
     *   sort      'name' or 'last' (latest appointment; a patient with none
     *             sorts by the date the record was created)
     *   dir       'asc' or 'desc'
     *   page      1-based; clamped to the last page
     *   per_page  rows per page, or 0 for all of them
     *
     * "Latest appointment" is the newest non-deleted appointment of any date,
     * as the list has always shown it -- a future one counts. (The query this
     * replaces did not skip deleted appointments, so a cancelled booking could
     * still appear as the last visit.)
     *
     * Returns ['rows' => [...], 'total' => matching patients, 'page' => the
     * page actually served, 'pages' => page count].
     */
    static function getPatientList(array $opts): array {
        $q = trim((string)($opts['q'] ?? ''));
        $area = trim((string)($opts['area'] ?? ''));
        $sort = (($opts['sort'] ?? 'last') === 'name') ? 'name' : 'last';
        $dir = (strtolower((string)($opts['dir'] ?? 'desc')) === 'asc') ? 'ASC' : 'DESC';
        $perPage = max(0, (int)($opts['per_page'] ?? 25));
        $page = max(1, (int)($opts['page'] ?? 1));

        $latest = "(SELECT pguid, adate, atype, aplace,
                           ROW_NUMBER() OVER (PARTITION BY pguid ORDER BY adate DESC, id DESC) AS rn
                    FROM appointments WHERE deleted IS NULL) la";
        $from = "FROM patients p LEFT JOIN $latest ON la.pguid = p.guid AND la.rn = 1";

        $where = ['p.deleted IS NULL'];
        $bind = [];
        if ($q !== '') {
            // Same matching rule as search() -- "a% b%" for several words,
            // or any word of the field starting with the term -- but with
            // the % and _ the user typed taken literally, and the whole
            // OR-group parenthesised so it cannot swallow the deleted test.
            $escaped = addcslashes($q, '\\%_');
            $terms = preg_split('/\s+/u', $escaped, -1, PREG_SPLIT_NO_EMPTY);
            $like1 = implode('% ', $terms) . '%';
            $like2 = '% ' . $like1;
            $bind[':t1'] = $like1;
            $bind[':t2'] = $like2;
            $ors = [];
            foreach (['p.pname', 'p.pamka', 'p.ptel'] as $col) {
                $ors[] = "$col LIKE :t1 OR $col LIKE :t2";
            }
            $where[] = '(' . implode(' OR ', $ors) . ')';
        }
        if ($area !== '') {
            // $area is a location's machine name; appointments store the
            // *name* it had in the language the user was on when saving, so
            // one place can sit in the table under its Greek and its English
            // name. Match all of them.
            $in = [];
            foreach (self::areaNames($area) as $i => $name) {
                $in[] = ":area$i";
                $bind[":area$i"] = $name;
            }
            $where[] = 'la.aplace IN (' . implode(',', $in) . ')';
        }
        // Extra conditions from the caller (the clinical-tag filters,
        // zpms_note_patient_filter_where()), with their own placeholders.
        foreach ((array)($opts['where'] ?? []) as $w) $where[] = $w;
        foreach ((array)($opts['bind'] ?? []) as $k => $v) $bind[$k] = $v;
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $db = dbConnection::getConnection();

        $st = $db->prepare("SELECT COUNT(*) $from $whereSql");
        foreach ($bind as $k => $v) $st->bindValue($k, $v, PDO::PARAM_STR);
        $st->execute();
        $total = (int)$st->fetchColumn();

        $pages = $perPage > 0 ? max(1, (int)ceil($total / $perPage)) : 1;
        $page = min($page, $pages);

        $order = ($sort === 'name')
            ? "p.pname $dir, p.id ASC"
            : "COALESCE(la.adate, p.cdate) $dir, p.id DESC";
        $sql = "SELECT p.id, p.pname, p.pamka, p.ptel, p.pemail, p.pdob, p.pgender, p.cdate,
                       la.adate AS last_adate, la.atype AS last_atype, la.aplace AS last_aplace,
                       EXISTS (SELECT 1 FROM appointments ao WHERE ao.pguid = p.guid AND ao.atype = 'operation' AND ao.deleted IS NULL) AS has_operation
                $from $whereSql ORDER BY $order";
        if ($perPage > 0) {
            $sql .= ' LIMIT :lim OFFSET :off';
        }
        $st = $db->prepare($sql);
        foreach ($bind as $k => $v) $st->bindValue($k, $v, PDO::PARAM_STR);
        if ($perPage > 0) {
            $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
            $st->bindValue(':off', ($page - 1) * $perPage, PDO::PARAM_INT);
        }
        $st->execute();

        return [
            'rows' => $st->fetchAll(),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * Every known place name, from the locations table: ['byName' => each
     * stored name (any language) => its machine name, 'names' => machine name
     * => every name it has, 'label' => machine name => [lang => name]].
     * appointments.aplace holds a *name*, in whichever language was active
     * when the appointment was saved, so the machine name is what ties
     * "Αθήνα" and "Athens" together.
     */
    private static function locationMaps(): array {
        $maps = ['byName' => [], 'names' => [], 'label' => []];
        $st = dbConnection::getConnection()->query("SELECT machinename, lang, name FROM locations ORDER BY id");
        foreach ($st->fetchAll() as $r) {
            $mn = (string)$r['machinename'];
            $name = (string)$r['name'];
            if ($mn === '' || $name === '') continue;
            $maps['byName'][$name] ??= $mn;
            $maps['names'][$mn][$name] = $name;
            $maps['label'][$mn][(string)$r['lang']] ??= $name;
        }
        return $maps;
    }

    /** The name shown for a place in $lang (falls back to any language, then the value as stored). */
    private static function placeLabel(array $maps, string $mn, string $lang, string $fallback): string {
        return $maps['label'][$mn][$lang] ?? (reset($maps['label'][$mn]) ?: $fallback);
    }

    /** Every stored name a machine name stands for, or [$area] if it is not one (a free-text place). */
    static function areaNames(string $area): array {
        $maps = self::locationMaps();
        return isset($maps['names'][$area]) ? array_values($maps['names'][$area]) : [$area];
    }

    /**
     * Places that appear on a non-deleted appointment, for the list's area
     * filter -- one entry per place, however many languages it was saved in.
     * Returns [['value' => machine name (or the raw text for a place that is
     * not in the locations table), 'label' => the name in $lang], ...].
     */
    static function appointmentPlaces(string $lang): array {
        $maps = self::locationMaps();
        $st = dbConnection::getConnection()->query(
            "SELECT DISTINCT aplace FROM appointments
             WHERE deleted IS NULL AND aplace IS NOT NULL AND aplace <> ''");
        $options = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $place) {
            $mn = $maps['byName'][$place] ?? null;
            $key = $mn ?? $place;
            $options[$key] = [
                'value' => $key,
                'label' => $mn !== null ? self::placeLabel($maps, $mn, $lang, $place) : $place,
            ];
        }
        usort($options, fn($a, $b) => $a['label'] <=> $b['label']);
        return $options;
    }

    /** Stored place name => the same place's name in $lang, for every place in the locations table. */
    static function placeLabels(string $lang): array {
        $maps = self::locationMaps();
        $labels = [];
        foreach ($maps['byName'] as $name => $mn) {
            $labels[$name] = self::placeLabel($maps, $mn, $lang, $name);
        }
        return $labels;
    }

    /**
     * The three figures on the list's summary line: patients on file, records
     * created in the last 30 days, and appointments dated today. All count
     * only non-deleted rows; $today is a 'Y-m-d' date in the app's own
     * timezone (passed in so the caller and the stored dates agree).
     */
    static function listSummary(string $today): array {
        $db = dbConnection::getConnection();
        $total = (int)$db->query("SELECT COUNT(*) FROM patients WHERE deleted IS NULL")->fetchColumn();

        $st = $db->prepare("SELECT COUNT(*) FROM patients WHERE deleted IS NULL AND cdate >= :since");
        $st->bindValue(':since', date('Y-m-d H:i:s', strtotime($today . ' 00:00:00 -30 days')), PDO::PARAM_STR);
        $st->execute();
        $new = (int)$st->fetchColumn();

        $st = $db->prepare("SELECT COUNT(*) FROM appointments a
                            JOIN patients p ON p.guid = a.pguid AND p.deleted IS NULL
                            WHERE a.deleted IS NULL AND a.adate >= :from AND a.adate < :to");
        $st->bindValue(':from', $today . ' 00:00:00', PDO::PARAM_STR);
        $st->bindValue(':to', date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00', PDO::PARAM_STR);
        $st->execute();
        $todayCount = (int)$st->fetchColumn();

        return ['total' => $total, 'new' => $new, 'today' => $todayCount];
    }

}

class appointmentsClassEx extends appointmentsClass {
    static function getAppointmentsForPatient($pguid, $order = 'ASC') {
        // Never trust $order as a raw SQL fragment, even though every
        // current call site passes a hardcoded literal -- whitelist
        // rather than interpolate an unvalidated value.
        $order = (strtoupper((string)$order) === 'DESC') ? 'DESC' : 'ASC';

        // Primary sort is by CALENDAR DATE, not the full adate datetime --
        // view_appointment.zetem's inline card only ever exposes a plain
        // type="date" field (no time-of-day) for editing an existing
        // appointment, so two appointments landing on the same day would
        // otherwise get silently ordered by a time-of-day value staff can
        // never see or change after creation (only edit_appointment.zetem's
        // initial datetime-local input sets it at all). Secondary sort by
        // id, always DESC regardless of $order -- same-day appointments
        // should show newest-created first when the page as a whole is
        // newest-first (patient_edit()'s own 'DESC' call), since id is a
        // reliable stand-in for creation order (cdate has only whole-second
        // precision and isn't indexed/sorted on elsewhere in this app).
        $sql = "SELECT * FROM appointments WHERE pguid=:pguid ORDER BY DATE(adate) $order, id DESC";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":pguid", $pguid, PDO::PARAM_STR);
        // $st->bindValue(":order", $order, PDO::PARAM_STR);

        $st->execute();

        $list = array();
        while( $row = $st->fetch() ) {
            $rclass = new appointmentsClass( "appointments" );
            $rclass->loadFields( $row );
            $list[] = $rclass;
        }

        return ($list);
    }

    // 1-based position of $appointmentId among the same patient's
    // appointments that fall on the same calendar date, ordered by id --
    // used by appointment_files_resolve_storage_path() (web/appointment_files.php)
    // to decide whether a date folder needs a "-2"/"-3"/... suffix.
    static function getSameDayPositionForPatient($pguid, $date, $appointmentId): int {
        $sql = "SELECT id FROM appointments WHERE pguid=:pguid AND deleted IS NULL AND DATE(adate)=:adate ORDER BY id ASC";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":pguid", $pguid, PDO::PARAM_STR);
        $st->bindValue(":adate", $date, PDO::PARAM_STR);
        $st->execute();

        $position = 1;
        while( $row = $st->fetch() ) {
            if((int)$row['id'] === (int)$appointmentId) {
                return $position;
            }
            $position++;
        }

        // appointment not found among non-deleted same-day rows (e.g. it
        // was itself soft-deleted) -- fall back to "1st" rather than 0
        return 1;
    }

}

// Attachments (photos/scanned documents) uploaded against a specific
// appointment -- see web/appointment_files.php for upload/delete/download
// and CLAUDE.md's appointment-files section for the on-disk layout this
// class's queries support.
class appointmentFilesClassEx extends appointmentFilesClass {

    // All attachments for one appointment, newest first -- powers the
    // "existing files" list on view_appointment.zetem.
    static function getFilesForAppointment($appointmentId): array {
        $sql = "SELECT * FROM appointment_files WHERE appointment_id=:appointment_id ORDER BY cdate DESC";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":appointment_id", $appointmentId, PDO::PARAM_INT);
        $st->execute();

        $list = array();
        while( $row = $st->fetch() ) {
            $rclass = new appointmentFilesClass();
            $rclass->loadFields( $row );
            $list[] = $rclass;
        }

        return ($list);
    }

    // IDOR-guarded single-file lookup for delete/download -- a file id
    // alone is never enough, it must also belong to the appointment named
    // in the URL, same guard shape as
    // userTokensClassEx::delete_by_id_for_uname()'s WHERE id=:id AND
    // uname=:uname (zeusfw/core/ClassExFW.php).
    static function sgetByIdForAppointment($fileId, $appointmentId) {
        $sql = "SELECT * FROM appointment_files WHERE id=:id AND appointment_id=:appointment_id";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":id", $fileId, PDO::PARAM_INT);
        $st->bindValue(":appointment_id", $appointmentId, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch();

        if($row) {
            $rclass = new appointmentFilesClass();
            $rclass->loadFields( $row );
            return $rclass;
        } else return (null);
    }
}

// Aggregated per-appointment edit history -- see
// web/classes/yaml/appointment_history.yaml's own docblock for the
// 5-minute-session design this table exists to support, and
// web/appointment_history.php for the write-side merge-or-insert logic
// (zpms_record_appointment_change()) that's the only thing that ever
// inserts/updates a row here.
class appointmentHistoryClassEx extends appointmentHistoryClass {

    // The one session row this appointment/user pair could still extend --
    // i.e. the most recent one, regardless of how long ago that was.
    // zpms_record_appointment_change() itself decides whether "most
    // recent" is actually within the 5-minute window; this just finds the
    // candidate to check that against.
    static function getMostRecentSession($appointmentId, string $cuser) {
        $sql = "SELECT * FROM appointment_history WHERE appointment_id=:appointment_id AND cuser=:cuser ORDER BY last_change_at DESC LIMIT 1";
        $st = dbConnection::getConnection()->prepare( $sql );
        $st->bindValue(":appointment_id", $appointmentId, PDO::PARAM_INT);
        $st->bindValue(":cuser", $cuser, PDO::PARAM_STR);
        $st->execute();
        $row = $st->fetch();

        if($row) {
            $rclass = new appointmentHistoryClass();
            $rclass->loadFields( $row );
            return $rclass;
        } else return (null);
    }

    // Every session across every one of a patient's appointments, newest
    // first -- powers the single, patient-level "Ιστορικό Αλλαγών" section
    // on edit_patient.zetem. Joined against `appointments` (not just a
    // plain WHERE ... IN) so the display layer can show which appointment
    // each session belongs to (zpms_patient_appointment_history_for_display()
    // reads the joined adate/atype columns directly off the raw row --
    // appointmentHistoryClass's own loadFields()/getters only know the
    // appointment_history table's own columns, so this deliberately
    // returns plain associative arrays instead of hydrated objects, same
    // as any other multi-table read in this app that doesn't need the
    // write-side convenience those classes exist for).
    static function getHistoryForAppointments(array $appointmentIds): array {
        if (empty($appointmentIds)) {
            return array();
        }

        $placeholders = implode(',', array_fill(0, count($appointmentIds), '?'));
        $sql = "SELECT ah.*, a.adate AS appointment_date, a.atype AS appointment_type
                FROM appointment_history ah
                JOIN appointments a ON a.id = ah.appointment_id
                WHERE ah.appointment_id IN ($placeholders)
                ORDER BY ah.last_change_at DESC";
        $st = dbConnection::getConnection()->prepare( $sql );
        foreach (array_values($appointmentIds) as $i => $id) {
            $st->bindValue($i + 1, $id, PDO::PARAM_INT);
        }
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

// The "Εκκρεμή Ραντεβού" waiting room table -- see
// web/classes/yaml/pending_appointments.yaml's own docblock for the full
// shape (a row here regardless of origin: booked on /consultation/new, or
// pulled in by bin/sync_google_calendar.php from a Calendar-native
// event). pending_appointments_list() (web/index.php) itself fetches the
// still-pending rows directly via the base class's own sgetAll(); this
// class exists for the one query specific enough to document separately.
class pendingAppointmentsClassEx extends pendingAppointmentsClass {

    // Powers the "Προηγούμενα Ραντεβού" section on
    // pending_appointments_list.zetem, below the still-pending list --
    // every pending_appointments row whose own appointment_datetime has
    // already passed and isn't cancelled, whether or not it ever synced
    // with Google Calendar (google_event_id) and whether or not it was
    // ever converted into a real `appointments`/patient record.
    //
    // Used to require google_event_id IS NOT NULL -- deliberately dropped:
    // pending_appointments_list() (web/index.php) now excludes any row
    // whose date has passed from the still-pending section above (staff
    // asked for that queue to only ever show upcoming/today's actionable
    // bookings, not clutter indefinitely with stale ones nobody acted on),
    // so a past, non-Calendar-synced booking needed somewhere to still be
    // visible -- otherwise it would simply vanish from the page the moment
    // its date passed, on an install with no Calendar integration
    // configured at all (every row's google_event_id stays NULL there
    // forever, so the old filter would have hidden every one of these).
    // This also fixed a narrower, pre-existing version of the same gap: a
    // row converted without ever having synced to Calendar previously had
    // nowhere to show up here either, despite being exactly the kind of
    // settled history this section exists for.
    //
    // Filtered on cancelled_at IS NULL -- an earlier version of this
    // deliberately did NOT filter on it, on the theory that a cancelled
    // event is still "history" either way. In practice that was wrong:
    // pending_appointment_delete() and bin/sync_google_calendar.php both
    // delete the event from Calendar itself when cancelling (see either's
    // own docblock), so a cancelled row was never a real appointment that
    // happened -- it was un-done, and showing it here read as "this
    // appointment is shown even though it was deleted," not as history.
    // converted_at is still NOT filtered on -- a converted row's patient
    // name links through to their real record (via converted_patient_id);
    // an unconverted one (a no-show, or simply never acted on before its
    // date passed) shows as plain text with its own "Επαναπρογραμματισμός"
    // (reschedule) action, since there's no patient record to link to and
    // -- unlike a converted or cancelled row -- it's still something a
    // reschedule can meaningfully apply to.
    static function getPastPendingAppointments(): array {
        $rows = self::sgetAll('appointment_datetime < NOW() AND cancelled_at IS NULL', null);
        usort($rows, fn($a, $b) => strcmp($b->getappointment_datetime(), $a->getappointment_datetime()));
        return $rows;
    }

    /**
     * One page of the same history, newest first: `$since` keeps rows at or
     * after that time, `$before` rows before it (either may be null). Returns
     * ['rows' => [...], 'total' => n] where total counts every matching row.
     */
    static function getPastPendingAppointmentsPage(?string $since, ?string $before, ?int $limit = null, int $offset = 0): array {
        $db = dbConnection::getConnection();
        $where = 'appointment_datetime < NOW() AND cancelled_at IS NULL';
        $bind = [];
        if ($since !== null) { $where .= ' AND appointment_datetime >= ?'; $bind[] = $since; }
        if ($before !== null) { $where .= ' AND appointment_datetime < ?'; $bind[] = $before; }
        $count = $db->prepare("SELECT COUNT(*) FROM pending_appointments WHERE $where");
        $count->execute($bind);
        $sql = "SELECT * FROM pending_appointments WHERE $where ORDER BY appointment_datetime DESC, id DESC";
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        }
        $st = $db->prepare($sql);
        $st->execute($bind);
        $rows = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $r = new pendingAppointmentsClass('pending_appointments');
            $r->loadFields($row);
            $rows[] = $r;
        }
        return ['rows' => $rows, 'total' => (int)$count->fetchColumn()];
    }
}
