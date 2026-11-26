<?php

include_once(__DIR__ . "/../config/db.php");       // load database parameters
// require_once(__DIR__ . '/../../config/db.php');

// Optional -- only present once an admin has set up the DocArc patient
// lookup integration (see config/docarc_api.php.in). Guarded with
// is_file() (unlike db.php above) since its absence is a normal,
// supported state, not a fatal misconfiguration.
if (is_file(__DIR__ . '/../config/docarc_api.php')) {
    include_once(__DIR__ . '/../config/docarc_api.php');
}

// Optional -- only present once an admin has set up the MedScribe integration
// (see config/medscribe_api.php.in). Same is_file() guard as docarc_api.php above.
if (is_file(__DIR__ . '/../config/medscribe_api.php')) {
    include_once(__DIR__ . '/../config/medscribe_api.php');
}

// Optional -- only present once an admin has set up the APYweb
// financial-info lookup integration (see config/apyweb_api.php.in).
// Same is_file() guard as docarc_api.php above.
if (is_file(__DIR__ . '/../config/apyweb_api.php')) {
    include_once(__DIR__ . '/../config/apyweb_api.php');
}

require_once(__FWDIR__ . '/bootstrap.php');
require_once(__DIR__ . '/api_patients.php');
require_once(__DIR__ . '/appointment_files.php');
require_once(__DIR__ . '/appointment_history.php');
require_once(__DIR__ . '/audit.php');
require_once(__DIR__ . '/note_tags.php');
require_once(__DIR__ . '/note_lists.php');
require_once(__DIR__ . '/apyweb_client.php');
require_once(__DIR__ . '/google_calendar_client.php');
require_once(__DIR__ . '/rbac.php');
require_once(__DIR__ . '/schedule_pages.php');
require_once(__DIR__ . '/system_update.php');
require_once(__DIR__ . '/schedule_calendar.php');
require_once(__DIR__ . '/zpms_mailer.php');


    ini_set('session.gc_maxlifetime', 3600);
    // cookie_lifetime is deliberately no longer overridden here -- the PHP
    // session cookie itself now always dies on browser close (lifetime 0,
    // set explicitly in zeusfw_session_start(), called from Kernel::boot()
    // below); persistence across browser restarts is delegated entirely to
    // the separate zeusfwrememberme cookie/user_tokens mechanism, same as
    // DocArc.

    // Project Zeus - Patient Registration System

    // zpms's own one-off setup that has to run at boot() 's app-hook point
    // (after the session/language/output-buffer are ready, before modules
    // are registered and the route is dispatched) -- see Kernel::boot()'s
    // own docblock (zeusfw core/kernel/Kernel.php) for the function_exists()
    // convention this follows.
    function zeusfw_app_boot() {
        locationsClassEx::setDefaultLocation();
    }

    $kernel = new Kernel($_SERVER, "../config");

    // Runs the whole request bootstrap + dispatch sequence that used to be
    // hand-written here: Request/Router/Renderer construction, session
    // start, the CSRF/lockout/login-redirect opt-ins below, remember-me
    // cookie resolution, language selection, module registration, route
    // matching + dispatch, and the final render/flush. See Kernel::boot()'s
    // own docblock for exactly what each step does and why.
    $kernel->boot([
        // Opt in to CSRF enforcement on the shared login_post() -- see
        // csrfClass::$enforceLogin's docblock (zeusfw core/lib/Csrf.php).
        // Safe to do unconditionally: web/templates/content/login.zetem
        // (zpms's own override of the core login form) always renders
        // csrf_field() now, so every real login submission already carries
        // a valid token.
        'csrf_login' => true,

        // Same reasoning for the shared webforms dispatcher -- see
        // csrfClass::$enforceWebforms's docblock. generateHTMLForm() already
        // renders csrf_field() into every DB-defined webform unconditionally
        // (framework-wide, harmless for apps that don't check it); this
        // just tells processform() to actually verify it for zpms's own
        // webforms.
        'csrf_webforms' => true,

        // Opt in to the brute-force lockout on the shared login_post() --
        // see LoginSecurityClass's docblock (zeusfw core/lib/UserLogin.php).
        // Safe to enable unconditionally: every account starts at
        // wrongpasscount=0, so this can't retroactively lock anyone out, it
        // only starts counting failed attempts from here on. Deliberately
        // NOT also calling enableAccountStatusEnforcement() here -- that
        // one requires first confirming every real account in this server's
        // users table actually has active=1 and expired=0 set (see the same
        // docblock for why an account can be working today without that
        // being true), which needs a human with production DB access to
        // check, not something this change can safely assume.
        'login_lockout' => true,

        // Redirect straight to /login instead of a bare 401 page for any
        // route with `access:` that an unauthenticated/unpermitted request
        // hits -- see SecurityClass::$loginRedirectUrl's own docblock
        // (zeusfw core/lib/Security.php). homepage() below applies the same
        // "go straight to /login" treatment to '/' itself, which has no
        // `access:` of its own (it renders different content per login
        // state rather than being gated) and so never reaches this
        // codepath.
        'login_redirect' => '/login',

        'default_language' => 'gr',
    ]);


/* ----- website handlers ----- */

    function homepage($params) {
        global $kernel;

        // Straight to /login rather than a "please login" landing page --
        // same "get an unauthenticated visitor to the login form with no
        // extra click" treatment SecurityClass::$loginRedirectUrl gives
        // every `access:`-gated route (see its own docblock); '/' has no
        // `access:` of its own since it renders different content per
        // login state, so it needs this one explicit check instead.
        if(!SecurityClass::userLoggedIn()) {
            header('location: ' . rel_url('/login'));
            exit();
        }

        // user is logged, so show a different page
        if(!isset($_SESSION['location'])) {
            $locname = null;
        } else $locname = $_SESSION['location'];

        $uname = $kernel->getUserName();
        $account = UsersClassEx::getUserAccount($uname);

        return Renderer::render("homepage.zetem", [
            'location' => $locname,
            'display_name' => $account ? $account->getname() : $uname,
            // Only Patients/New Patient/QR generation live on the homepage
            // now -- everything else (profile, settings, backups) is
            // reachable from the nav menu, same access decision it already
            // makes for the same destinations (config/settings.info.yaml's
            // menu.main).
            'can_view_patients' => rbacClass::isPermitted(ZPMS_PERM_PATIENTS_VIEW_LIST),
            'can_create_patients' => rbacClass::isPermitted(ZPMS_PERM_PATIENTS_NEW_PATIENT),
            // New "Ραντεβού" card -- links to the same "Εκκρεμή Ραντεβού"
            // waiting room the nav's own Calendar Sync/Pending
            // Appointments entries already point at (pending_appointments_list(),
            // which -- since the earlier "bring back the calendar sync
            // menu item" change -- lists both pending AND previous/real
            // appointments on one page), rather than a second, separate
            // appointments page. Gated on the same permission that page
            // itself requires, so this card never links anywhere a
            // viewer would immediately get refused from.
            'can_manage_appointments' => rbacClass::isPermitted(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE),
            // The signed-in user's own notes box (saved through the
            // userprofile module, see web/modules/userprofile/userprofile.php).
            'notes_html' => $account ? zpms_profile_notes_load((int)$account->getid()) : '',
        ]);
    }


    /**
     * Rows-per-page choices on the patients list, as strings ('all' is
     * everything). A function, not a const: this file's top-level statements
     * after Kernel::boot() never run -- boot() dispatches the request and
     * exits first -- so only functions are available to handlers.
     */
    function zpms_list_per_page_choices(): array {
        return ['10', '25', '50', '100', 'all'];
    }

    /**
     * The patients list address for a given state, e.g.
     * /patients?sort=name&dir=asc&per_page=50&page=2. Values equal to the
     * default are left out so ordinary links stay short. $state keys: q,
     * area, sort, dir, per_page, page.
     */
    function zpms_patients_url(array $state): string {
        $query = [];
        foreach (['q', 'area'] as $k) {
            if (($state[$k] ?? '') !== '') $query[$k] = $state[$k];
        }
        // Clinical-tag filters: tag_<key>=value (web/note_tags.php).
        foreach (($state['tags'] ?? []) as $k => $v) {
            if ($v !== '') $query['tag_' . $k] = $v;
        }
        if (($state['sort'] ?? 'last') !== 'last' || ($state['dir'] ?? 'desc') !== 'desc') {
            $query['sort'] = $state['sort'];
            $query['dir'] = $state['dir'];
        }
        if ((string)($state['per_page'] ?? 25) !== '25') $query['per_page'] = $state['per_page'];
        if ((int)($state['page'] ?? 1) > 1) $query['page'] = (int)$state['page'];
        return rel_url('/patients') . ($query ? '?' . http_build_query($query) : '');
    }

    /**
     * One patient as the list and the search dropdown show it, from a row of
     * patientsClassEx::getPatientList(): initials and avatar tone, age, AMKA,
     * contact, the latest appointment (date, place in the current language,
     * operation or not, upcoming or not) and the record's address.
     */
    function zpms_patient_list_row(array $r, array $placeLabels, string $today): array {
        $palette = 6;
        $name = trim((string)$r['pname']);
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $w) $initials .= mb_strtoupper(mb_substr($w, 0, 1));

        $age = null;
        $dob = $r['pdob'] ? date_create((string)$r['pdob']) : false;
        if ($dob && $dob <= new DateTime('now')) $age = $dob->diff(new DateTime('now'))->y;

        $last = null;
        if ($r['last_adate']) {
            $day = substr((string)$r['last_adate'], 0, 10);
            $last = [
                'date' => formatDate($r['last_adate']),
                'is_operation' => ($r['last_atype'] === 'operation'),
                'place' => $placeLabels[(string)$r['last_aplace']] ?? (string)$r['last_aplace'],
                'upcoming' => ($day > $today),
            ];
        }

        return [
            'id' => (int)$r['id'],
            'name' => $name,
            'initials' => $initials,
            'tone' => (mb_ord(mb_substr($name, 0, 1) ?: 'A') + count($words)) % $palette,
            'age' => $age,
            'gender' => zpms_normalize_gender($r['pgender']),
            'amka' => (string)$r['pamka'],
            'tel' => (string)$r['ptel'],
            'email' => (string)$r['pemail'],
            'last' => $last,
            'operated' => !empty($r['has_operation']),
            'url' => rel_url('/patient/' . $r['id'] . '/edit'),
        ];
    }

    /**
     * /patients -- the patient list. Everything it can be asked is in the
     * address, read from the real query string (zeusfw's RequestClass::
     * getParams()): q (search), area, sort=name|last, dir=asc|desc, page,
     * per_page=10|25|50|100|all. Every value is checked against a fixed list
     * and quietly falls back to its default, so a hand-edited address never
     * errors. The older /patients/sort/{key}/{order} address is redirected to
     * the query form by patients_list_legacy_sort().
     */
    function patients_list($params) {
        global $kernel, $Request;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_VIEW_LIST)))return $errmsg;

        $in = isset($Request) ? $Request->getParams() : $_GET;
        $str = function ($key, $max) use ($in) {
            $v = $in[$key] ?? '';
            return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        };

        $state = [
            'q' => $str('q', 100),
            'area' => $str('area', 64),
            'sort' => ($str('sort', 8) === 'name') ? 'name' : 'last',
            'per_page' => in_array($str('per_page', 4), zpms_list_per_page_choices(), true) ? $str('per_page', 4) : '25',
            'page' => max(1, (int)$str('page', 6)),
        ];
        // Clinical-tag filters (diagnosis, level, procedure: `search: true` in
        // config/note_tags.yaml) -- tag_<key>=value.
        $state['tags'] = [];
        foreach (zpms_note_search_tags() as $k => $tdef) {
            $state['tags'][$k] = $str('tag_' . $k, 100);
        }
        // Names read A-Z first, appointments newest first -- as the list always did.
        $dirIn = strtolower($str('dir', 4));
        $state['dir'] = in_array($dirIn, ['asc', 'desc'], true) ? $dirIn : (($state['sort'] === 'name') ? 'asc' : 'desc');

        $tagBind = [];
        $tagWhere = array_filter($state['tags'], 'strlen') && zpms_note_table_exists(dbConnection::getConnection(), 'note_fields')
            ? zpms_note_patient_filter_where($state['tags'], true,
                rbacClass::isPermitted(ZPMS_PERM_APPOINTMENT_VIEW) || rbacClass::isPermitted(ZPMS_PERM_APPOINTMENT_EDIT), 'p.id', $tagBind)
            : [];
        $result = patientsClassEx::getPatientList([
            'where' => $tagWhere,
            'bind' => $tagBind,
            'q' => $state['q'],
            'area' => $state['area'],
            'sort' => $state['sort'],
            'dir' => $state['dir'],
            'page' => $state['page'],
            'per_page' => ($state['per_page'] === 'all') ? 0 : (int)$state['per_page'],
        ]);
        $state['page'] = $result['page'];

        $today = date('Y-m-d');
        // A place is stored under the name it had in the language active when
        // the appointment was saved; show it in the current language.
        $lang = $kernel->getCurrentLanguage();
        $placeLabels = patientsClassEx::placeLabels($lang);
        $rows = [];
        foreach ($result['rows'] as $r) {
            $rows[] = zpms_patient_list_row($r, $placeLabels, $today);
        }

        // Pager: first, last, and a window around the current page.
        $pages = $result['pages'];
        $pageLinks = [];
        if ($state['per_page'] !== 'all' && $pages > 1) {
            $cur = $state['page'];
            $show = array_unique(array_filter([1, $cur - 1, $cur, $cur + 1, $pages], fn($n) => $n >= 1 && $n <= $pages));
            sort($show);
            $prev = 0;
            foreach ($show as $n) {
                if ($prev && $n - $prev > 1) $pageLinks[] = ['gap' => true];
                $pageLinks[] = ['n' => $n, 'current' => ($n === $cur), 'url' => zpms_patients_url(array_merge($state, ['page' => $n]))];
                $prev = $n;
            }
        }

        $perPage = ($state['per_page'] === 'all') ? 0 : (int)$state['per_page'];
        $total = $result['total'];
        $from = $total ? ($perPage ? ($state['page'] - 1) * $perPage + 1 : 1) : 0;
        $to = $total ? ($perPage ? min($total, $state['page'] * $perPage) : $total) : 0;

        // Header sort links: the active column flips direction, the other
        // starts from its natural one. Changing the sort goes back to page 1.
        $sortUrls = [];
        foreach (['name' => 'asc', 'last' => 'desc'] as $key => $natural) {
            $dir = ($state['sort'] === $key) ? ($state['dir'] === 'asc' ? 'desc' : 'asc') : $natural;
            $sortUrls[$key] = zpms_patients_url(['sort' => $key, 'dir' => $dir, 'page' => 1] + $state);
        }

        return Renderer::render("patients_list.zetem", [
            'rows' => $rows,
            'state' => $state,
            'total' => $total,
            'from' => $from,
            'to' => $to,
            'pages' => $pages,
            'page_links' => $pageLinks,
            'prev_url' => ($state['page'] > 1) ? zpms_patients_url(array_merge($state, ['page' => $state['page'] - 1])) : null,
            'next_url' => ($state['page'] < $pages && $state['per_page'] !== 'all') ? zpms_patients_url(array_merge($state, ['page' => $state['page'] + 1])) : null,
            'sort_urls' => $sortUrls,
            'areas' => patientsClassEx::appointmentPlaces($lang),
            'summary' => patientsClassEx::listSummary($today),
            'per_page_choices' => zpms_list_per_page_choices(),
            'searching' => ($state['q'] !== '' || $state['area'] !== '' || array_filter($state['tags'], 'strlen')),
            'clinical_filters' => zpms_note_filter_fields($state['tags']),
            'can_create_patient' => rbacClass::isPermitted(ZPMS_PERM_PATIENTS_NEW_PATIENT),
            'can_edit_appointment' => rbacClass::isPermitted(ZPMS_PERM_APPOINTMENT_EDIT),
        ]);
    }

    /** Old /patients/sort/{key}/{order} bookmarks -> the query-string list. */
    function patients_list_legacy_sort($params) {
        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_VIEW_LIST)))return $errmsg;

        $sort = (($params['key'] ?? '') === 'name') ? 'name' : 'last';
        $order = $params['order'] ?? ($sort === 'name' ? '1' : '0');
        $dir = ($order === '1') ? 'asc' : 'desc';
        header('location: ' . zpms_patients_url(['sort' => $sort, 'dir' => $dir]));
        exit();
    }

    function patients_search_post($params) {
        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_VIEW_LIST)))return $errmsg;

        $term = trim((string)($_POST['search-term'] ?? ''));
        header('location: ' . zpms_patients_url(['q' => $term]));
        exit();
    }

    /** Old /patients/search/{term} links -> /patients?q=term. */
    function patients_list_search($params) {
        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_VIEW_LIST)))return $errmsg;

        header('location: ' . zpms_patients_url(['q' => trim(urldecode((string)($params['term'] ?? '')))]));
        exit();
    }

    function patients_list_search_ajax($params) {
        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_VIEW_LIST)))return $errmsg;

        // The search-as-you-type dropdown on /patients (web/js/patient-search.js).
        // Same matching, deleted-patient exclusion and area filter as the list
        // itself (patientsClassEx::getPatientList()), so "view all results"
        // shows exactly the patients counted here. POST keeps the typed text
        // out of the access log; nothing about the search is logged.
        global $kernel;
        $limit = 6;
        $term = mb_substr(trim((string)($_POST['sterm'] ?? '')), 0, 100);
        $area = mb_substr(trim((string)($_POST['area'] ?? '')), 0, 64);

        $list = [];
        $total = 0;
        if ($term !== '') {
            $result = patientsClassEx::getPatientList([
                'q' => $term, 'area' => $area,
                'sort' => 'last', 'dir' => 'desc', 'page' => 1, 'per_page' => $limit,
            ]);
            $total = $result['total'];
            $placeLabels = patientsClassEx::placeLabels($kernel->getCurrentLanguage());
            $today = date('Y-m-d');
            foreach ($result['rows'] as $r) {
                $row = zpms_patient_list_row($r, $placeLabels, $today);
                $list[] = [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'initials' => $row['initials'],
                    'tone' => $row['tone'],
                    'age' => $row['age'],
                    'amka' => $row['amka'],
                    'tel' => $row['tel'],
                    'operated' => $row['operated'],
                    'last' => $row['last'],
                    'link' => $row['url'],
                ];
            }
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'list' => $list,
            'total' => $total,
            'all_url' => zpms_patients_url(['q' => $term, 'area' => $area]),
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }
    /**
     * The patient form's gender radio ('patient-gender'): "M", "F" or "" for
     * not set. Anything else a request might send (a tampered value, a
     * lowercase letter) is treated as not set, never stored as-is -- the
     * column only ever holds 'M', 'F' or NULL.
     */
    function zpms_normalize_gender($value): ?string {
        return in_array($value, ['M', 'F'], true) ? $value : null;
    }

    /**
     * The interface text the page scripts (web/js/scripts.js,
     * web/js/appointment-files.js) show -- status lines, button labels,
     * confirm() prompts -- looked up in the dictionary like template text and
     * handed to the browser as one object, window.zpmsText, by
     * zpms_js_text_script() (rendered once per page in page/main.zetem).
     * The scripts use zpmsText.<key>; none of them carries wording of its own.
     */
    function zpms_js_text(): array {
        return [
            'pasteUnsupported' => t('Not supported by this browser'),
            'pasteNoImage' => t('No image was found in the clipboard'),
            'pasteDenied' => t('Could not access the clipboard -- check the browser permissions'),
            'uploading' => t('Uploading...'),
            'uploadFailed' => t('The upload failed'),
            'uploadNetworkError' => t('Network error during the upload'),
            'uploadTimeout' => t('The upload took too long -- check your connection and try again'),
            'cancel' => t('Cancel'),
            'view' => t('View'),
            'delete' => t('Delete'),
            'confirmDeleteFile' => t('Deleting the file is permanent. Are you sure you want to continue?'),
            'noFiles' => t('There are no attached files'),
            'deleteFailed' => t('The deletion failed'),
            'deleteNetworkError' => t('Network error during the deletion'),
            'telShort' => t('Tel'),
            'amka' => t('AMKA'),
            'dupMany' => t('Patients with this name already exist:'),
            'dupOne' => t('A patient with this name already exists:'),
            'useDetails' => t('Use these details'),
            'loadRecord' => t('Load record'),
            'filledFrom' => t('The details of @name were filled in from the existing record.'),
            // Update from git (web/js/system-update.js)
            'sysUpdConfirm' => t('Start the update now? The site keeps running while it works.'),
            'sysUpdConfirmSchema' => t('This will also APPLY the database changes. Make sure the backup box is ticked. Start the update now?'),
            'sysUpdRunning' => t('The update is running...'),
            'sysUpdSuccess' => t('The update finished successfully.'),
            'sysUpdFailed' => t('The update failed or was refused -- see the log below.'),
            'sysUpdIdle' => t('No update is running.'),
            'sysUpdNetwork' => t('Could not reach the server.'),
            'sysUpdFetching' => t('Fetching the branches from git...'),
            'sysUpdNoBranches' => t('No branches are available.'),
            'sysUpdPreviewing' => t('Checking what would change...'),
            'sysUpdNotSetUp' => t('The update tools are not set up on this server.'),
            // Appointment schedule (web/js/schedule.js, schedule-picker.js)
            'schedCancelledHere' => t('A booking was cancelled here'),
            'schedCancelledShort' => t('cancelled'),
            'schedSelected' => t('Selected time'),
            'schedDetails' => t('Details'),
            'schedCheckHead' => t('Availability check'),
            'schedChecking' => t('Checking...'),
            'schedStatusOk' => t('Check passed'),
            'schedStatusWarn' => t('Allowed, with a warning'),
            'schedStatusBad' => t('Not allowed'),
            'schedReasonMissing' => t('The reason is missing'),
            'schedReasonMissingText' => t('The check passed. Write the reason to enable saving.'),
            'schedReasonPlaceholder' => t('e.g. conference, personal commitment'),
            'schedNothingInWay' => t('Nothing stands in the way.'),
            'schedNoNoteClear' => t('No note: only the changes made for this date are removed.'),
            'schedDoctorOnly' => t('Doctor only'),
            'schedHandlesTip' => t('Drag the handles of the selection to change its start or end.'),
            'schedMinutesAt' => t('@minutes minutes · @location'),
            'schedPatPast' => t('The "applies from" date cannot be earlier than today: past weeks keep the pattern they had.'),
            'schedPatSince' => t('The current pattern has applied since @date.'),
            'schedPatVersion' => t('Applied from @from to @to'),
            'schedRemoteLink' => t('Meeting link'),
            'schedRemoteNumber' => t('Patient\'s number (to call or message)'),
            'schedThisAppointment' => t('This appointment'),
            'schedOverrideNeeded' => t('Tick the override to book inside the surgery shade.'),
            'schedPickHint' => t('Choose a location and a date, then drag on the calendar to choose the time.'),
            'schedChooseTime' => t('Choose the time by dragging on the calendar.'),
            'schedNoFree' => t('There is no free time on this day. Try another date or location.'),
            'schedMinutes' => t('minutes'),
            'schedAvailable' => t('free'),
            'schedReserved' => t('Reserved'),
            'schedSurgery' => t('Surgery'),
            'schedSurgeryAt' => t('Surgery: @location'),
            'schedBookingAt' => t('Booking: @location'),
            'schedPatient' => t('Patient @id'),
            'schedPendingLabel' => t('Pending appointment'),
            'schedBooked' => t('Booked'),
            'schedNothingHere' => t('Nothing can be selected here: it is booked, reserved or outside the schedule.'),
            'schedHintBook' => t('Press on a green cell and drag down to choose the time of the appointment (15-minute steps).'),
            'schedHintEdit' => t('Drag on the calendar to choose the time to change.'),
            'schedSummary' => t('@minutes minutes · @location · @kind'),
            'schedTool_book' => t('Appointment'),
            'schedTool_available' => t('Open'),
            'schedTool_surgery' => t('Surgery'),
            'schedTool_hold' => t('Reserved'),
            'schedTool_clear' => t('Back to the pattern'),
            'schedReasonRequired' => t('Reason (required)'),
            'schedNoteOptional' => t('Note (optional)'),
            'schedNotePlaceholder' => t('e.g. first visit, bringing an MRI'),
            'schedAllLocations' => t('Reserve the same time at every location too'),
            'schedP_not_available' => t('This time is not available (@time).'),
            'schedP_held' => t('This time is reserved (@time). @note'),
            'schedP_surgery_here' => t('There is surgery here at @time.'),
            'schedP_overlap' => t('Overlaps another booking (@location, @start–@end).'),
            'schedP_travel_conflict' => t('Not enough travel time to the booking at @location (@start–@end): @minutes minutes are needed.'),
            'schedP_surgery_shadow' => t('The doctor is operating at @location (@start–@end, plus @minutes minutes of travel). @note'),
            'schedP_gap_before' => t('Leaves @minutes minutes free before the neighbouring booking.'),
            'schedP_gap_after' => t('Leaves @minutes minutes free after it, up to the next booking.'),
            'schedP_has_reservation' => t('A booking is in the way: @location, @start–@end. Move it first.'),
            'schedP_surgery_conflict' => t('Another surgery at @location (@start–@end) is too close.'),
            'schedP_invalid_interval' => t('This time interval is not valid.'),
            'schedP_invalid_date' => t('This date is not valid.'),
            'schedNoGaps' => t('No gaps: this sits right against a booking or the edge of the available time.'),
            'schedFailed' => t('Could not complete the request.'),
            'schedNetwork' => t('Network error. Try again.'),
            'schedOverride' => t('Book inside the surgery shade anyway (doctor only)'),
            'schedOnlyDoctor' => t('Only the doctor can book inside a surgery shade.'),
            'schedSuggestions' => t('Suggestions without gaps:'),
            'schedSugg_after' => t('right after a booking'),
            'schedSugg_before' => t('right before a booking'),
            'schedSugg_start' => t('at the start of the available time'),
            'schedEarlier' => t('‹ 15 min earlier start'),
            'schedLater' => t('15 min later end ›'),
            'schedBook' => t('Create an appointment @start–@end'),
            'schedSave' => t('Save @start–@end'),
            'schedStranded' => t('This would leave a booking outside the schedule:'),
            'schedPast' => t('Past dates cannot be changed.'),
            'schedPatAvailable' => t('Available'),
            'schedPatHold' => t('Reserved (with a reason)'),
            'schedPatSurgery' => t('Surgery'),
            'schedPatRow' => t('Row @row: @reason'),
            'schedPatErr_weekday' => t('check the day'),
            'schedPatErr_times' => t('check the times (15-minute steps, start before end)'),
            'schedPatErr_kind' => t('check the type'),
            'schedPatErr_slot' => t('the slot length must be 15 to 240 minutes in 15-minute steps'),
            'schedPatErr_note' => t('a reason is required for surgery and reserved times'),
            'schedPatErr_note_long' => t('the reason is too long (255 characters at most)'),
            'schedPatErr_overlap' => t('overlaps another row of the same day'),
            'schedPatStranded' => t('The pattern was not saved: these future bookings would end up outside it. Move them first:'),
            'schedFromTo' => t('From \\ To'),
            'schedTravelInvalid' => t('Check the travel times: each must be a whole number from 0 to 600.'),
            // Clinical tags in the note boxes (web/js/note-box.js)
            'ztList' => t('List'),
            'ztChangeField' => t('Change field'),
            'ztRemoveTag' => t('Remove tag'),
            'ztTakeAll' => t('All of it'),
            'ztNextBlank' => t('Next blank'),
            'ztWrite' => t('Write'),
            'ztFromList' => t('list'),
            'ztCurrent' => t('current'),
            'ztTimes' => t('@n times'),
            'ztTotal' => t('Total: @n tablets'),
            'ztCheckLevel' => t('Check the level'),
            'confirmLoad' => t('A patient with this name already exists. Do you want to load the existing patient record? The details you entered will not be saved.'),
            // Search dropdown on /patients (web/js/patient-search.js).
            'psResults' => t('Search results'),
            'psOne' => t('1 result'),
            'psMany' => t('@count results'),
            'psAll' => t('View all results…'),
            'psSearching' => t('Searching…'),
            'psNone' => t('No patient matches your search.'),
            'psFailed' => t('The search failed. Try again.'),
            'psNoAppointments' => t('No appointments yet'),
            'psAppointment' => t('Appointment'),
            'psOperation' => t('Operation'),
            'psUpcoming' => t('Upcoming'),
            // Pending booking -> patient record (web/js/pending-convert.js).
            'pcLast' => t('Last appointment'),
            'pcNoAppointments' => t('No appointments yet'),
            'pcUseThis' => t('This is the patient'),
            'pcLinked' => t('The appointment will be added to the existing record:'),
            'pcSubmitExisting' => t('Add appointment to this record'),
            'pcSubmitNew' => t('Create record & appointment'),
            'pcBookingName' => t('Name on the booking'),
            'pcAddTitle' => t('Add to the existing record?'),
            'pcAddText' => t('The appointment will be added to the record of this patient. Is this the same person?'),
            'pcAddYes' => t('Yes, it is the same patient'),
            'pcBack' => t('Back'),
            'pcWhichTitle' => t('Is the patient already on file?'),
            'pcWhichText' => t('These patients on file may be the same person as the booking. Choose the record, or create a new one.'),
            'pcNew' => t('No, create a new patient record'),
        ];
    }

    function zpms_js_text_script(): string {
        $json = json_encode(zpms_js_text(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        return '<script>window.zpmsText = ' . $json . ';</script>';
    }

    /**
     * A name (or other free text) made safe for HTML and wrapped in <b>, for
     * a t() placeholder in a flash message: the dictionary text itself never
     * carries markup, so the emphasis travels with the value.
     */
    function zpms_bold($text): string {
        return '<b>' . htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8') . '</b>';
    }

    /**
     * The patient with this id, or null when it does not exist or is
     * soft-deleted. Every handler that opens, edits or adds to a patient
     * by its URL id goes through this, so a deleted record behaves like a
     * missing one (it can only come back through a database restore).
     */
    function zpms_live_patient($id): ?patientsClass {
        if ($id === null || $id === '' || !ctype_digit((string)$id)) return null;
        $pat = patientsClass::sgetById((int)$id);
        return ($pat && $pat->getdeleted() === null) ? $pat : null;
    }

    /** Same for an appointment: null when missing, deleted, or its patient is deleted. */
    function zpms_live_appointment($id): ?appointmentsClass {
        if ($id === null || $id === '' || !ctype_digit((string)$id)) return null;
        $ap = appointmentsClass::sgetById((int)$id);
        if (!$ap || $ap->getdeleted() !== null) return null;
        $pat = patientsClassEx::sgetByGuid($ap->getpguid());
        return ($pat && $pat->getdeleted() === null) ? $ap : null;
    }

    /** Flash "record not found" and go back to the patients list (or answer FAILED to an autosave). */
    function zpms_patient_not_found(): void {
        global $kernel;
        if (isset($_POST['use_ajax'])) {
            echo "FAILED";
            exit();
        }
        $kernel->addStatus('error', t('The patient record was not found!'));
        header('location: '.rel_url('/patients'));
        exit();
    }

    /**
     * Identity-header data for the patient record page (edit_patient.zetem,
     * "patient-identity" card): initials for the avatar, an age label in the
     * same "58y 5m" shape the date-of-birth field's own client-side badge
     * uses (web/js/scripts.js dateAgo()), and the appointment/operation
     * counts plus last/next visit dates shown next to it. Computed from the
     * already-loaded, non-deleted appointment list, so it costs no extra
     * query. "Last" and "next" compare calendar dates only (today counts as
     * "last"), matching how appointments are shown everywhere else.
     */
    function zpms_patient_identity(patientsClass $pat, array $appointments): array {
        $name = trim((string)$pat->getpname());
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $w) {
            $initials .= mb_strtoupper(mb_substr($w, 0, 1));
        }

        $age = '';
        $dobRaw = $pat->getpdob();
        $dob = $dobRaw ? date_create((string)$dobRaw) : false;
        if ($dob && $dob <= new DateTime('now')) {
            $diff = $dob->diff(new DateTime('now'));
            $age = $diff->y . 'y ' . $diff->m . 'm';
        }

        $visits = 0;
        $operations = 0;
        $today = date('Y-m-d');
        $last = null;
        $next = null;
        foreach ($appointments as $ap) {
            if ($ap->getdeleted() != null) continue;
            if ($ap->getatype() == 'operation') $operations++; else $visits++;
            $day = substr((string)$ap->getadate(), 0, 10);
            if ($day === '') continue;
            if ($day <= $today) {
                if ($last === null || $day > $last) $last = $day;
            } else {
                if ($next === null || $day < $next) $next = $day;
            }
        }

        return [
            'initials' => $initials,
            'gender' => zpms_normalize_gender($pat->getpgender()),
            'age' => $age,
            'visits' => $visits,
            'operations' => $operations,
            'last' => $last,
            'next' => $next,
        ];
    }

    /**
     * zpms_note_clinical_picture() for the record page, with each visit's
     * place shown in the current language (a place is stored under the name
     * it had when the appointment was saved).
     */
    function zpms_clinical_picture_for_page(patientsClass $pat, bool $withAppointments, array $anchors): array {
        global $kernel;
        $clinical = zpms_note_clinical_picture(dbConnection::getConnection(), (int)$pat->getid(), $withAppointments, $anchors);
        if (!empty($clinical['groups'])) {
            $labels = patientsClassEx::placeLabels($kernel->getCurrentLanguage());
            foreach ($clinical['groups'] as &$g) {
                if ($g['place'] !== '') $g['place'] = $labels[$g['place']] ?? $g['place'];
            }
            unset($g);
        }
        return $clinical;
    }

    function patient_edit($params) {
        global $kernel;

        // Viewing a patient's page and actually saving changes to it are
        // gated separately -- see ZPMS_PERM_PATIENTS_VIEW_LIST's own
        // docblock in web/rbac.php. A holder of only patients-view-list
        // (e.g. the secretary role) can open this page and read
        // everything on it; patient_edit_post() below still requires
        // patients-edit-patient regardless of what a tampered request
        // submits, and $canEditPatient/$canEditAppointment (computed
        // below) drive edit_patient.zetem/view_appointment.zetem
        // rendering the page fully read-only (disabled fields, no
        // save/appointment/attachment controls) when the viewer lacks
        // the corresponding edit permission.
        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_VIEW_LIST)))return $errmsg;

        $canEditPatient = rbacClass::isPermitted(ZPMS_PERM_PATIENTS_EDIT_PATIENT);
        $canEditAppointment = rbacClass::isPermitted(ZPMS_PERM_APPOINTMENT_EDIT);
        // Read-only counterpart -- see ZPMS_PERM_APPOINTMENT_VIEW's own
        // docblock in web/rbac.php. An editor already implies "can view",
        // so the full-card branch below checks either permission.
        $canViewAppointment = rbacClass::isPermitted(ZPMS_PERM_APPOINTMENT_VIEW);
        $canDeletePatient = rbacClass::isPermitted(ZPMS_PERM_PATIENTS_DELETE_PATIENT);
        $canViewFinancials = rbacClass::isPermitted(ZPMS_PERM_PATIENT_FINANCIAL_VIEW);

        if(!isset($params['id'])) {
            $kernel->addStatus('error', t('The patient record was not found!'));
            return ("patients doesn't exist");
        }

        // $pc = new patientsClass();
        // $pat = $pc->getById($params['id']);
        // error_log("\n$params: " .print_r($params, 1)."\n");
        $pat = zpms_live_patient($params['id']);
        if (!$pat) {
            zpms_patient_not_found();
        }
        zpms_audit('patient_viewed', ['patient' => $pat]);

        // Read-only financial-info block (APYweb integration) -- silent
        // no-op (null) when unconfigured/unreachable/no match, see
        // apyweb_client.php's own docblock for why this has no
        // user-facing error unlike an interactive lookup. Gated on
        // ZPMS_PERM_PATIENT_FINANCIAL_VIEW (see that constant's own
        // docblock in web/rbac.php) -- a viewer without it never triggers
        // the outbound APYweb lookup at all, not just a hidden block.
        if ($canViewFinancials) {
            $financials = zpms_apyweb_fetch_financials($pat->getpname());
            $hasFinancials = $financials !== null && (
                count($financials['invoices']) > 0
                || count($financials['operations']) > 0
                || count($financials['fee_reports']) > 0
            );
        } else {
            $financials = null;
            $hasFinancials = false;
        }

        // echo "<pre>patient: " . print_r($pat, 1) . "</pre>";
        $app_list = appointmentsClassEx::getAppointmentsForPatient($pat->getguid(), 'DESC');
        // $loc = locationsClass::sgetAll();
        $loc = locationsClassEx::sgetAll( $kernel->getCurrentLanguage() );

        // A viewer with neither appointment-edit nor appointment-view
        // (e.g. a role holding only patients-view-list) never sees the
        // full appointment/operation cards (view_appointment.zetem --
        // notes, dates, attachments) -- instead gets a compact, read-only
        // summary listing just the date and location of each. A holder of
        // appointment-view but not appointment-edit still gets the full
        // card, just rendered read-only (see 'can_edit' below) -- only one
        // of these two arrays is ever built, since edit_patient.zetem
        // renders one or the other, never both.
        $apprender = array();
        $appdates = array();
        $appointmentSummary = array();
        // Collected across every appointment, not just the loop's own
        // $ap -- feeds zpms_patient_appointment_history_for_display()
        // below so edit_patient.zetem can show one combined, patient-wide
        // "Ιστορικό Αλλαγών" section instead of a separate one per
        // appointment card (view_appointment.zetem no longer renders one
        // at all -- see that template's own comment).
        $appointmentIdsForHistory = array();
        // Every attachment across every appointment, newest appointment
        // first -- feeds the record page's "Έγγραφα" sidebar so a file can be
        // found without opening each appointment row (see edit_patient.zetem).
        $allFiles = array();
        $noteAnchors = array();
        foreach($app_list as $ap) {

            if($ap->getdeleted() == null) {
                if ($canEditAppointment || $canViewAppointment) {
                    // Where this card sits on the page, for the clinical summary's links.
                    $noteAnchors[(int)$ap->getid()] = '#app-' . (count($apprender)+1);
                    $apFiles = appointmentFilesClassEx::getFilesForAppointment($ap->getid());
                    $apLabel = (($ap->getatype() == 'operation') ? t('Operation') : t('Appointment')) . ' ' . formatDate($ap->getadate());
                    foreach($apFiles as $f) {
                        $allFiles[] = [
                            'name' => $f->getfile_name(),
                            'size' => appointment_files_format_size($f->getfile_size()),
                            'is_image' => str_starts_with((string)$f->getmime_type(), 'image/'),
                            'url' => rel_url('/appointment/' . $ap->getid() . '/files/' . $f->getid() . '/download'),
                            'appointment_label' => $apLabel,
                            'appointment_anchor' => '#app-' . (count($apprender)+1),
                        ];
                    }
                    $apRemote = zpms_remote_label($ap->getremote_platform());
                    $apprender[] = [
                        'index' => count($apprender),
                        // Summary shown on the collapsed row; the full,
                        // editable card below ('markup') opens in place.
                        'row' => [
                            'date' => $ap->getadate(),
                            'is_operation' => ($ap->getatype() == 'operation'),
                            'place' => $ap->getaplace() . ($apRemote !== '' ? ' · ' . $apRemote : ''),
                            'note' => mb_strimwidth(zpms_first_line(zpms_note_strip((string)$ap->getanote())), 0, 220, '…'),
                            'file_count' => count($apFiles),
                        ],
                        'markup' => Renderer::render('view_appointment.zetem', [
                                                        'action' => rel_url('/appointment/' . $ap->getid() . '/edit'),
                                                        'index' => count($apprender)+1,
                                                        'checked' => "checked",/*(!count($apprender)?"checked":""),*/
                                                        'id' => $params['id'],
                                                        'patient' => $pat,
                                                        'appointment' => $ap,
                                                        'locations' => $loc,
                                                        'files' => $apFiles,
                                                        'can_edit' => $canEditAppointment
                                                    ]),
                        'attributes' => new Attributes()
                    ];
                    $appdates[] = [ 'index' => count($apprender), 'date' => $ap->getadate() ];
                    $appointmentIdsForHistory[] = (int)$ap->getid();
                } else {
                    $appointmentSummary[] = [
                        'date' => $ap->getadate(),
                        'location' => $ap->getaplace(),
                    ];
                }
            }
        }

        return (Renderer::render("edit_patient.zetem", [
            'action' => 'edit',
            'id' => $params['id'],
            'patient' => $pat,
            'appdates' => $appdates,
            'appointments' => $apprender,
            'identity' => zpms_patient_identity($pat, $app_list),
            'all_files' => $allFiles,
            'appointment_summary' => $appointmentSummary,
            'patient_history' => zpms_patient_appointment_history_for_display($appointmentIdsForHistory),
            // Clinical tags in the notes: allergy line and «Κλινική εικόνα» (web/note_tags.php).
            'clinical' => zpms_clinical_picture_for_page($pat, $canEditAppointment || $canViewAppointment, $noteAnchors),
            'financials' => $financials,
            'has_financials' => $hasFinancials,
            'can_edit_patient' => $canEditPatient,
            'can_edit_appointment' => $canEditAppointment,
            'can_view_appointment' => $canViewAppointment,
            'can_delete_patient' => $canDeletePatient,
            // "New document" button: opens MedScribe on this patient (config/medscribe_api.php).
            'medscribe_new_document_url' => zpms_medscribe_new_document_url((string)$pat->getguid()),
        ]));
    }
    function patient_edit_post($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_EDIT_PATIENT)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            if(isset($_POST['use_ajax'])) {
                echo "FAILED";
                exit();
            }
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/patients'));
            exit();
        }

        if(isset($_POST['delete'])) {
            $kernel->addStatus('warning', t('Editing the record was cancelled.'));
            header('location: '.rel_url('/patients'));
            exit();
        }            

        if(!isset($params['id'])) {
            return ("patient doesn't exist");
        }

        // error_log("Get patient: " . print_r($params, 1 ));
        // echo "this is the post version<br/>";
        $pat = zpms_live_patient($params['id']);
        if (!$pat) {
            zpms_patient_not_found();
        }

        // Which fields this save actually changes (names only) -- for the
        // audit log. Autosave posts the whole form on every keystroke
        // pause, so a save that changes nothing is not logged at all.
        $auditFields = ['pname', 'pdob', 'pamka', 'ptel', 'paddr', 'pemail', 'pnote', 'pgender'];
        $before = [];
        foreach ($auditFields as $f) { $before[$f] = (string)$pat->{'get' . $f}(); }

        $pat->loadFields([
            'cuser' => $kernel->getUserName(),
            'cdate' => getDBtime(),
            'pname' => $_POST['patient-name'],
            'pdob' => getDBformattime($_POST['patient-dob']),
            'pamka' => $_POST['patient-amka'],
            'ptel' => $_POST['patient-telephone'],
            'paddr' => $_POST['patient-address'],
            'pemail' => $_POST['patient-email'],
            'pnote' => $_POST['patient-note']
        ]);
        // loadFields() skips null values, so "not set" has to go through the
        // setter. Only touched when the form actually sent the radio group,
        // so a request without it (an older client, a script) leaves the
        // stored value alone instead of clearing it.
        if (array_key_exists('patient-gender', $_POST)) {
            $pat->setpgender(zpms_normalize_gender($_POST['patient-gender']));
        }

        $res = $pat->update();

        $changed = [];
        foreach ($auditFields as $f) {
            if ((string)$pat->{'get' . $f}() !== $before[$f]) $changed[] = $f;
        }
        if ($res && $changed) {
            zpms_audit('patient_updated', ['patient' => $pat, 'detail' => zpms_audit_fields($changed)]);
        }
        // Tagged values in the patient note (web/note_tags.php).
        if ($res && in_array('pnote', $changed, true)) {
            zpms_note_fields_sync_patient($pat);
        }

        if(isset($_POST['use_ajax'])) {
            if($res) {
                echo "OK";
            } else {
                echo "FAILED";
            }
            exit();
        }

        if($res) {
            $kernel->addStatus('notice', t('The record of patient @name has been saved.', ['name' => zpms_bold($pat->getpname())]));
        } else {
            $kernel->addStatus('error', t('The record could not be saved.'));
        }

        header('location: '.rel_url('/patient/'.$pat->getid().'/edit'));
        exit();
        // return '';
        // patients_list(['notice' => 'Ο φάκελος του ασθενή ' + $pat->getpname() . ' έχει αποθηκευτεί.']);
    
        // return (Renderer::render("edit_patients.zetem", ['notice' => 'data were saved', 'id' => $params['id'], 'patient' => $pat]));
    }


    function patient_new($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_NEW_PATIENT)))return $errmsg;

        $pc = new patientsClass([
            'pname' => '', //randomAlpha(12, 2),
            'pdob' => getDBtime(),  //'1977-07-29 00:00:00',
            'pamka' => '', //randomNumber(11),
            'ptel' => '', //randomNumber(10),
            'pemail' => '', //randomEmail(),
            'paddr' => '', //randomAlnum(12, 3),
            'pnote' => '', //randomALnum(20,10)
        ]);
        
        // $pat = $pc->getById($params['id']);
        // A brand-new, not-yet-saved patient form is always fully
        // editable -- reaching this handler already required
        // patients-new-patient above, so there's no read-only case here.
        return (Renderer::render("edit_patient.zetem", [
            'action' => 'new',
            'id' => null,
            'patient' => $pc,
            'can_edit_patient' => true,
            'can_edit_appointment' => true,
            // Never relevant for a not-yet-saved patient -- the danger-
            // zone block is also gated on $action != 'new', so this is
            // belt-and-suspenders against relying on evaluation order
            // alone for the undefined-variable case.
            'can_delete_patient' => false
        ]));
    }

    function patient_delete($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_DELETE_PATIENT)))return $errmsg;

        // Was a plain GET link (a bare <a href>, no server-side check at
        // all beyond the role) -- deleting a patient record (and cascading
        // their appointments below) from a mere GET request is a classic
        // CSRF hole: a crafted link, <img> tag, or malicious page could
        // silently delete a record for any logged-in staff member who just
        // loads it. Now POST-only (see config/settings.info.yaml) with a
        // real CSRF token, submitted via the small form patients_list.zetem
        // now renders instead of a bare link.
        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/patients'));
            exit();
        }

        $pat = zpms_live_patient($params['id']);
        if (!$pat) {
            zpms_patient_not_found();
        }

        $dtime = getDBtime();    // make delete time same for patient and appointments
                            // so to be able to recover them later

        // also delete all records of appointments for this patient
        $app_list = appointmentsClassEx::getAppointmentsForPatient($pat->getguid());
        foreach($app_list as $ap) {
            $ap->setdeleted( $dtime );
            $ap->update();
            // $ap->delete();
        }

        $pat->setdeleted( $dtime );
        $pat->update();
        // The tagged values of the patient's notes are hidden with it (web/note_tags.php).
        zpms_note_fields_hide_for(null, $pat->getguid(), $dtime);
        zpms_audit('patient_deleted', ['patient' => $pat, 'detail' => 'appointments=' . count($app_list)]);

        // $pat->delete();

        $kernel->addStatus('warning', t('The record of patient @name was deleted successfully.', ['name' => zpms_bold($pat->getpname())]));
        header('location: '.rel_url('/patients'));
        exit();
    }


    function patient_new_post($params) {
        global $kernel;


        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_NEW_PATIENT)))return $errmsg;

        error_log('\nAjax request: '. $kernel->isAjaxRequest()?"true":"false" . "\n");

        if(isset($_POST['use_ajax'])) {
            echo "REJECTED";
            exit();
        }

        if(!isset($_POST['submit']) && !isset($_POST['submitedit']))exit();

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/patient/new'));
            exit();
        }

        // echo "this is the post version<br/>";
        $pc = new patientsClass([
            // 'guid' => 
            'id' => null,
            'cuser' => $kernel->getUserName(),
            'cdate' => getDBtime(),
            'pname' => $_POST['patient-name'],
            'pdob' => getDBformattime($_POST['patient-dob']),
            'pamka' => $_POST['patient-amka'],
            'ptel' => $_POST['patient-telephone'],
            'paddr' => $_POST['patient-address'],
            'pemail' => $_POST['patient-email'],
            'pnote' => $_POST['patient-note'],
            'pgender' => zpms_normalize_gender($_POST['patient-gender'] ?? null),
            'guid' => guid()
        ]);
        // print_r( $pc );

        $pc->insert();
        zpms_audit('patient_created', ['patient' => $pc]);
        zpms_note_fields_sync_patient($pc);

        $kernel->addStatus('notice', t('A new record was created for patient @name', ['name' => zpms_bold($pc->getpname())]));

        if(isset($_POST['submitedit']))
            header('location: '.rel_url('/patient/'.$pc->getid().'/edit'));
        else
            header('location: '.rel_url('/patients'));

        exit();
    }

    /**
     * Live duplicate-name check for the "new patient" form
     * (edit_patient.zetem, action=='new'), shared as-is by
     * /consultation/new (the phone-booking screen -- see
     * consultation_new_namecheck in config/settings.info.yaml) and
     * /consultation/pending/{id}/convert (pending_appointment_convert_namecheck).
     * Called on every keystroke (debounced client-side, see
     * [data-check-duplicate] in scripts.js) so staff are warned before
     * creating a second record for someone already on file, and can
     * either jump straight to the existing one (edit_patient.zetem) or
     * pull that patient's phone/AMKA/email straight into the form
     * they're already filling in (new_consultation.zetem's "fill" mode --
     * see scripts.js). Name-only search scope (unlike the general
     * patients_list_search_ajax, which also matches ptel/pamka) since a
     * phone/AMKA coincidence isn't a "same patient name" duplicate --
     * phone/email are still included in each match's payload below purely
     * so the "fill" mode has something to copy, not as extra search
     * criteria.
     */
    function patient_new_check_name($params) {
        header('Content-Type: application/json');

        if (rbacClass::require(ZPMS_PERM_PATIENTS_NEW_PATIENT)) {
            http_response_code(401);
            echo json_encode(['matches' => []]);
            exit();
        }

        $term = trim((string)($_POST['pname'] ?? ''));

        if (mb_strlen($term) < 2) {
            echo json_encode(['matches' => []]);
            exit();
        }

        $found = patientsClassEx::search($term, ['pname'], true, 8);

        $matches = [];
        foreach ((array)$found as $p) {
            $matches[] = [
                'id' => $p->getid(),
                'name' => $p->getpname(),
                'amka' => $p->getpamka(),
                'phone' => $p->getptel(),
                'email' => $p->getpemail(),
                'link' => rel_url('/patient/' . $p->getid() . '/edit'),
            ];
        }

        echo json_encode(['matches' => $matches]);
        exit();
    }

    function appointment_edit_post($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            if(key_exists('use_ajax', $_POST)) {
                echo "FAILED";
                exit();
            }
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '. $_SERVER['HTTP_REFERER']);
            exit();
        }

        if(isset($_POST['delete'])) {
            // CSRF was already verified above, in this same request -- delete
            // directly instead of redirecting through a second GET hop to
            // /appointment/{id}/delete, which used to have no CSRF check of
            // its own (that route now requires POST + a token too, so a
            // plain redirect here wouldn't even satisfy it anymore -- see
            // appointment_perform_delete()).
            appointment_perform_delete($params['id']);
        }

        if(!isset($params['id'])) {
            return ("patients doesn't exist");
        }

        $ap = zpms_live_appointment($params['id']);
        if (!$ap) {
            zpms_patient_not_found();
        }

        // Captured before any of the setters below run, so each field can
        // be diffed against what was actually already stored -- this is
        // what zpms_record_appointment_change() logs (see
        // web/appointment_history.php), and it deliberately only counts a
        // field as "changed" when its value actually differs, never just
        // "present in this POST": loader.js's own autosave always submits
        // the WHOLE form on every keystroke debounce, so without this
        // diff every autosave call would look like all three fields were
        // just edited.
        $oldPlace = $ap->getaplace();
        $oldDate = $ap->getadate();
        $oldNote = $ap->getanote();
        $changedFields = [];

        // $ap->setaplace($_POST['appointment-place']);
        // Null-safe -- same pattern already used by patient_appointment_new_post()
        // for this identical lookup. A machine name with no matching row (empty
        // locations table, or one deleted between page load and submit) used to
        // be an uncaught fatal error (getname() on null) instead of just saving
        // an empty place, a real crash on a plain edit-and-save.
        // Date, time and place of an appointment on a patient record are free:
        // nothing here is checked against the schedule. (An appointment that
        // still holds a slot from when it was a pending appointment gives the
        // slot up below if its date, time or place changes.)
        $loc = locationsClassEx::getbyMachineName($_POST['appointment-place'] ?? '', $kernel->getCurrentLanguage());
        $newPlace = !isset($_POST['appointment-place']) ? $oldPlace : ($loc ? $loc->getname() : '');
        if ($newPlace !== $oldPlace) {
            $changedFields[] = 'appointment-place';
        }
        $ap->setaplace($newPlace);

        // we cannot search for appointment-date, because of special handling of
        // date fields in the view page, we must search for appointmenet-date-?
        // where ? is the appointment index in the view page, we do not care for
        // the index itself, but for the value of that key
        // ON THE OTHER HAND
        // in the single page new appointment, the post field
        // is named 'appointment-date'
        $newDate = $oldDate;
        foreach($_POST as $postkey => $postval) {
            if(strstr($postkey, "appointment-date")) {
                // error_log($postkey . ' ==> ' . print_r($postkey, 1));
                $newDate = getDBformattime($postval);    //$_POST['appointment-date']));
                // The card posts the date only: the same day must not wipe the
                // time the appointment was booked for.
                if (!preg_match('/\d{1,2}:\d{2}/', (string)$postval) && date('Y-m-d', strtotime($newDate)) === date('Y-m-d', strtotime($oldDate))) {
                    $newDate = $oldDate;
                }
                $ap->setadate($newDate);
            }
        }
        if ($newDate !== $oldDate) {
            $changedFields[] = 'appointment-date';
        }

        $newNote = $_POST['appointment-notes'];
        if ($newNote !== $oldNote) {
            $changedFields[] = 'appointment-notes';
        }
        $ap->setanote($newNote);

        // atype is deliberately never read/set here -- it's fixed at
        // creation (see patient_appointment_new()'s own comment for where
        // it's actually decided) and this form carries no editable control
        // for it at all, so there's nothing in $_POST to trust or ignore.

        $ap->update();
        zpms_sched_set_note_for_ref(dbConnection::getConnection(), $ap->getguid(), (string)$newNote);
        // Tagged values in the note (web/note_tags.php) -- only when the note
        // itself changed: autosave posts the whole card on every pause.
        if (in_array('appointment-notes', $changedFields, true)) {
            zpms_note_fields_sync_appointment($ap);
        }
        if (in_array('appointment-date', $changedFields, true) || in_array('appointment-place', $changedFields, true)) {
            // No longer the time that was booked: the slot is given up (kept as history).
            zpms_sched_release_slot($ap->getguid(), 'appointment_id=' . (int)$ap->getid(), 'edited');
        }
        // Only a changed date or place is pushed: the card autosaves the note on
        // every pause in typing, and a Calendar call each time would be slow.
        if (in_array('appointment-date', $changedFields, true) || in_array('appointment-place', $changedFields, true)) {
            zpms_appointment_sync_to_calendar($ap);
        }

        zpms_record_appointment_change((int)$ap->getid(), $kernel->getUserName(), $changedFields);
        if ($changedFields) {
            zpms_audit_appointment('appointment_updated', $ap, zpms_audit_fields($changedFields));
        }

        // error_log('patient appointment saved');
        if(key_exists('use_ajax', $_POST)) {
            // error_log("\nused AJAX\n");
            echo "OK";
            exit();
        }
        // error_log('\nREFERER: '. $_SERVER['HTTP_REFERER']."\n");
        header('location: '. $_SERVER['HTTP_REFERER']);
    }


    // Shared by appointment_delete() (the direct route -- CSRF-checked
    // there) and appointment_edit_post()'s delete branch above (CSRF
    // already checked earlier in that same request) -- actually performs
    // the soft-delete and redirects, so a delete triggered from the inline
    // appointment card no longer needs a second GET hop through a
    // separate route to do the real work.
    function appointment_perform_delete($id) {
        global $kernel;

        $ap = new appointmentsClass();
        $app = $ap->getById($id);
        $app->setdeleted( getDBtime() );
        $app->update();
        zpms_note_fields_hide_for((int)$app->getid(), null, (string)$app->getdeleted());
        zpms_sched_release_slot($app->getguid(), 'appointment_id=' . (int)$app->getid(), 'deleted');
        zpms_appointment_calendar_delete($app);
        zpms_audit_appointment('appointment_deleted', $app);

        // $app->delete();

        $kernel->addStatus('warning', t('The appointment was deleted successfully.'));

        // Appointments are always viewed from inside their patient's own
        // record, so that's always the right place to land back on --
        // resolved directly from the just-deleted appointment's own
        // pguid, rather than trusting a Referer/route-history value that
        // could be missing, spoofed, or simply wrong.
        $pat = patientsClassEx::sgetByGuid($app->getpguid());
        $s = $pat ? rel_url('/patient/'.$pat->getid().'/edit') : rel_url('/patients');
        header('location: '.$s);
        exit();
    }

    function appointment_delete($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)))return $errmsg;

        // Was a plain GET link with no CSRF check of its own -- a crafted
        // link/<img>/malicious page could silently delete an appointment
        // for any logged-in staff member who just loaded it. Now POST-only
        // (see config/settings.info.yaml) with a real CSRF token.
        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/patients'));
            exit();
        }

        appointment_perform_delete($params['id']);
    }

    // Renders the "new appointment"/"new operation" form -- type is
    // decided once, right here, entirely by which of the two functions
    // below called this ("Νέο Ραντεβού" vs "Νέο Χειρουργείο" on
    // edit_patient.zetem, two separate GET routes/links, see
    // patient_operation_new()'s own comment for why a query string
    // couldn't be used for this instead). There's no dropdown anywhere in
    // this flow; edit_appointment.zetem just displays whichever type this
    // resolved to as a fixed label and carries it through to
    // patient_appointment_new_post() via a hidden field (always POSTing
    // back to the plain /newappointment route regardless of which page
    // rendered the form), and once saved it's permanent --
    // appointment_edit_post() never touches atype at all.
    function patient_appointment_new_render($params, string $atype) {
        global $kernel;

        // Was missing entirely -- neither this function nor either of its
        // two GET routes (config/settings.info.yaml) had any access check,
        // so a specific patient's name/DOB/AMKA/etc. rendered into this
        // form (below) was reachable by anyone who could guess/enumerate a
        // patient id, logged in or not. Same permission appointment_edit_post()/
        // appointment_delete()/every appointment_file_* handler already
        // requires for this exact resource -- there is no separate
        // "create" permission for appointments.
        if(($errmsg = rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)))return $errmsg;

        if(!isset($params['id'])) {
            return ("User could not be found");
        }

        // error_log('\nSERVER: ' . print_r($_SERVER, 1));

        if(isset($_POST['use_ajax'])) {
            // if this is an AJAX request, then do nothing, because the record doesn't exist yet!
            echo "REJECTED";
            exit();
        }

        // error_log("\npatient_appointment_new: ".print_r($params, 1)."\n");
        $p = zpms_live_patient($params['id']);
        if (!$p) {
            zpms_patient_not_found();
        }

        $loc = locationsClassEx::sgetAll( $kernel->getCurrentLanguage() );
        // $loc = locationsClass::sgetAll();

        $ap = new appointmentsClass([
            'adate' => getDBtime(),
            'aplace' => locationsClassEx::getCurrentLocation(),
            'anote' => '', //print_r( $_SERVER, 1) /*'notes'*/
            'atype' => $atype,
        ]);
        // $kernel->setS
        // $pat = $pc->getById($params['id']);
        return (Renderer::render("edit_appointment.zetem", [
            'action' => rel_url('/appointment/' . $params['id'] . '/newappointment'),
            'id' => null,
            'appointment' => $ap,
            'patient' => $p,
            'locations' => $loc
        ]));
    }

    function patient_appointment_new($params) {
        return patient_appointment_new_render($params, 'appointment');
    }

    function patient_operation_new($params) {
        return patient_appointment_new_render($params, 'operation');
    }

    function patient_appointment_new_post($params) {
        global $kernel;

        // Was missing entirely -- CSRF alone doesn't imply the requester
        // is logged in (a session/token exists for anonymous visitors
        // too), so this endpoint would create a real appointment record
        // for any patient id from an unauthenticated request. Same
        // permission every other appointment-mutating handler requires.
        if(($errmsg = rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/patient/'.$params['id'].'/edit'));
            exit();
        }

        // error_log("<pre>patient_appointment_new_post: ".print_r($params, 1)."</pre>");
        // error_log("\nPatient id: " );
        if(isset($_POST['cancel'])) {
            $kernel->addStatus('warning', t('Editing the appointment was cancelled.'));
            header('location: '.rel_url('/patient/'.$params['id'].'/edit'));
            exit();
        }            

        if(!isset($_POST['submit'])) {

        }
             
        $pat = zpms_live_patient($params['id']);
        if(!$pat) {
            zpms_patient_not_found();
        }

        // Carried through as a hidden field from patient_appointment_new()
        // above (which is what actually decided it, from which "Add ..."
        // button was clicked) -- not user-editable on this form, no
        // dropdown, and never touched again after this insert.
        $atype = ($_POST['appointment-type'] ?? '') === 'operation' ? 'operation' : 'appointment';

        // Appointments made on a patient record are not held to the schedule: any
        // date, time and place is accepted, and no slot is booked (the schedule
        // rules apply to pending appointments only).
        $loc = locationsClassEx::getbyMachineName($_POST['appointment-place'] ?? '', $kernel->getCurrentLanguage());

        // echo "this is the post version<br/>";
        $app = new appointmentsClass([
            // 'guid' =>
            'id' => null,
            // Was hardcoded to the literal string 'admin' regardless of
            // who was actually logged in -- every appointment created via
            // this handler misattributed itself in the audit trail. Every
            // other creation handler in this file (patient_new_post(),
            // appointment_files.php's upload) already uses this.
            'cuser' => $kernel->getUserName(),
            'cdate' => getDBtime(),
            'adate' => getDBformattime($_POST['appointment-date']),
            'aplace' => ($loc)?$loc->getname():'',
            'anote' => $_POST['appointment-notes'],
            'atype' => $atype,
            'guid' => guid(),
            'pguid' => $pat->getguid()
        ]);
        // print_r( $pc );

        $app->insert();
        zpms_audit('appointment_created', ['patient' => $pat, 'appointment_id' => $app->getid(), 'detail' => 'type=' . $app->getatype()]);
        zpms_note_fields_sync_appointment($app);
        // Appointments and operations go to Google Calendar too (not free time).
        zpms_appointment_sync_to_calendar($app);

        // error_log('\nREFERER: '. $_SERVER['HTTP_REFERER']."\n");

        $kernel->addStatus('notice', t('A new appointment was created.'));
        header('location: '.rel_url('/patient/'.$pat->getid().'/edit'));
    }

    /**
     * Every currently-defined location's display name, for the <select>
     * on the booking/edit/convert forms -- same locationsClassEx source
     * view_appointment.zetem's own location field already reads,
     * returned as plain strings (not objects) since pending_appointments.
     * location is a plain varchar, same convention appointments.aplace
     * already uses.
     */
    function zpms_pending_appointment_location_options(): array {
        global $kernel;
        $names = [];
        foreach (locationsClassEx::sgetAll($kernel->getCurrentLanguage()) as $loc) {
            $names[] = $loc->getname();
        }
        return $names;
    }

    /**
     * Every active, non-expired account holding the 'doctor' RBAC role
     * (web/rbac_seed.php) -- who a consultation booking can be assigned
     * to, and who the notification email goes to. Not a user_rolesClassEx
     * method (zeusfw's own helper only resolves roles for a given user,
     * never the reverse -- see core/user_rolesClassEx.php's own
     * docblock), so this is a plain join, same "write the SQL zeusfw's
     * generic helpers don't cover" pattern zpms already uses elsewhere
     * (e.g. the fee-sync/patient-lookup queries in this file).
     *
     * @return array<int, array{id:int, uname:string, name:string, email:string}>
     */
    function zpms_pending_appointment_doctor_options(): array {
        $doctorRole = rolesClassEx::sgetByName('doctor');
        if (!$doctorRole) {
            return [];
        }

        $st = dbConnection::getConnection()->prepare(
            "SELECT u.id, u.uname, u.name, u.email
               FROM users u
               JOIN user_roles ur ON ur.user_id = u.id
              WHERE ur.role_id = :role_id AND u.active = 1 AND u.expired = 0
              ORDER BY u.name"
        );
        $st->bindValue(':role_id', (int)$doctorRole->getid(), PDO::PARAM_INT);
        $st->execute();

        $doctors = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $doctors[] = [
                'id' => (int)$row['id'],
                'uname' => $row['uname'],
                'name' => $row['name'],
                'email' => $row['email'],
            ];
        }
        return $doctors;
    }

    /**
     * Resolves a submitted doctor id against the real, current list of
     * doctor accounts (zpms_pending_appointment_doctor_options() above)
     * rather than trusting the posted value blindly -- a tampered
     * appointment-user field could otherwise name any users.id at all,
     * doctor or not. Returns the matching doctor row, or null if the
     * submitted id doesn't resolve to one.
     */
    function zpms_resolve_assigned_doctor(?string $submittedId): ?array {
        $submittedId = (int)($submittedId ?? 0);
        if (!$submittedId) {
            return null;
        }
        foreach (zpms_pending_appointment_doctor_options() as $doctor) {
            if ($doctor['id'] === $submittedId) {
                return $doctor;
            }
        }
        return null;
    }

    /**
     * Pushes a pending_appointments row's current fields to its Calendar
     * event -- create if it has no google_event_id yet, otherwise patch
     * the existing one in place. Shared by consultation_new_post() and
     * pending_appointment_edit_post(); entirely a no-op, silently, when
     * googleCalendarClass::isEnabled() is false (not configured yet) --
     * never blocks or fails the pending-row save itself, matching every
     * other optional integration in this app family's fail-soft
     * convention.
     */
    function zpms_pending_appointment_sync_to_calendar(pendingAppointmentsClass $pending): void {
        if (!googleCalendarClass::isEnabled()) {
            return;
        }

        // The booked length (15-minute steps) and, for a remote appointment,
        // how to reach the patient -- so the Calendar event says it too.
        $duration = (int)$pending->getduration_minutes() ?: ZPMS_CONSULTATION_DEFAULT_DURATION_MINUTES;
        $notes = (string)($pending->getnotes() ?? '');
        if ($pending->getremote_platform()) {
            $remoteLine = zpms_remote_label($pending->getremote_platform()) . ': ' . $pending->getremote_contact()
                . ($pending->getremote_code() ? ' (' . $pending->getremote_code() . ')' : '');
            $notes = trim($remoteLine . "\n" . $notes);
        }

        if ($pending->getgoogle_event_id() === null) {
            $eventId = googleCalendarClass::createEvent(
                $pending->getid(),
                $pending->getpatient_name(),
                $pending->getappointment_datetime(),
                $duration,
                $pending->getpatient_phone() ?? '',
                $pending->getpatient_amka() ?? '',
                $pending->getpatient_email() ?? '',
                $pending->getlocation() ?? '',
                $notes
            );
            if ($eventId === null) {
                return;
            }
            $pending->setgoogle_event_id($eventId);
        } else {
            googleCalendarClass::updateEvent(
                $pending->getgoogle_event_id(),
                $pending->getpatient_name(),
                $pending->getappointment_datetime(),
                $duration,
                $pending->getpatient_phone() ?? '',
                $pending->getpatient_amka() ?? '',
                $pending->getpatient_email() ?? '',
                $pending->getlocation() ?? '',
                $notes
            );
        }
        $pending->setgoogle_synced_at(getDBtime());
        $pending->update();
    }

    function consultation_new($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE)))return $errmsg;

        $doctors = zpms_pending_appointment_doctor_options();

        // The calendar page (/schedule) sends the chosen place and time along.
        global $Request;
        $get = isset($Request) ? $Request->getParams() : $_GET;
        $prefillTime = fn($v) => preg_match('/^\d{2}:\d{2}$/', (string)$v) ? (string)$v : '';

        return (Renderer::render("new_consultation.zetem", [
            'calendar_enabled' => googleCalendarClass::isEnabled(),
            'booking_picker' => zpms_booking_picker([
                'loc' => (string)($get['loc'] ?? ''),
                'date' => zpms_sched_valid_date($get['date'] ?? null) ? $get['date'] : '',
                'start' => $prefillTime($get['start'] ?? ''),
                'end' => $prefillTime($get['end'] ?? ''),
                'kind' => 'appointment',
            ]),
            'prefill_note' => mb_substr((string)($get['note'] ?? ''), 0, 255),
            'doctors' => $doctors,
            // Preselected (not just the sole <option> left available) --
            // a practice with one doctor account shouldn't make staff
            // click a dropdown with nothing to actually choose between.
            'preselected_doctor_id' => count($doctors) === 1 ? $doctors[0]['id'] : null,
        ]));
    }

    function consultation_new_post($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/consultation/new'));
            exit();
        }

        // Validated against the real, current doctor-account list
        // (zpms_resolve_assigned_doctor()) rather than trusted from the
        // posted value directly -- see that function's own docblock.
        $assignedDoctor = zpms_resolve_assigned_doctor($_POST['appointment-user'] ?? null);

        // No patient/appointment row yet -- see pending_appointments.yaml's
        // own docblock for why this table exists at all: a patient record
        // is only ever created once the patient actually shows up and the
        // doctor asks for one (pending_appointment_convert_post() below).
        $pendingGuid = guid();

        // Books the slot first (nothing is saved if it is not allowed). A form
        // without the booking block (an older client) keeps the plain
        // date + location fields and books nothing.
        $booking = zpms_booking_from_post($pendingGuid, 'appointment', (string)($_POST['appointment-notes'] ?? ''));
        if ($booking['mode'] === 'error') {
            $kernel->addStatus('error', htmlspecialchars($booking['message'], ENT_QUOTES, 'UTF-8'));
            header('location: '.rel_url('/consultation/new'));
            exit();
        }

        $pending = new pendingAppointmentsClass([
            'id' => null,
            'cuser' => $kernel->getUserName(),
            'cdate' => getDBtime(),
            'guid' => $pendingGuid,
            'patient_name' => $_POST['patient-name'],
            'patient_phone' => $_POST['patient-telephone'] ?? '',
            'patient_amka' => $_POST['patient-amka'] ?? '',
            'patient_email' => $_POST['patient-email'] ?? '',
            'appointment_datetime' => $booking['mode'] === 'ok' ? $booking['datetime'] : getDBformattime($_POST['appointment-date']),
            'location' => $booking['mode'] === 'ok' ? $booking['name'] : ($_POST['appointment-location'] ?? ''),
            'duration_minutes' => $booking['mode'] === 'ok' ? $booking['duration'] : null,
            'assigned_user_id' => $assignedDoctor['id'] ?? null,
            'notes' => $_POST['appointment-notes'] ?? '',
        ]);
        if ($booking['mode'] === 'ok') {
            zpms_booking_apply_remote($pending, $booking['remote']);
        }
        try {
            $pending->insert();
        } catch (Throwable $e) {
            // The save failed: the slot just booked for it never existed.
            dbConnection::getConnection()->prepare('DELETE FROM slot_reservations WHERE ref_guid = ?')->execute([$pendingGuid]);
            throw $e;
        }
        zpms_audit('pending_created', ['detail' => 'pending_id=' . (int)$pending->getid()]);

        zpms_pending_appointment_sync_to_calendar($pending);

        // Never blocks the save above on failure -- a booking that
        // already happened over the phone must go through regardless of
        // whether the notification email does. A missing/unresolved
        // doctor selection (an un-migrated form field, or a tampered
        // request) just means no email to send, silently -- not a reason
        // to reject an otherwise-valid booking.
        $emailSent = $assignedDoctor ? zpms_send_appointment_assignment_email($pending, $assignedDoctor) : false;

        $kernel->addStatus('notice', ($pending->getgoogle_event_id()
                ? t('A pending appointment was registered for @name (synced with Google Calendar).', ['name' => zpms_bold($pending->getpatient_name())])
                : t('A pending appointment was registered for @name.', ['name' => zpms_bold($pending->getpatient_name())])));

        if ($assignedDoctor && !$emailSent) {
            $kernel->addStatus('warning', t('The notification email could not be sent to @name.', ['name' => htmlspecialchars($assignedDoctor['name'] ?: $assignedDoctor['uname'], ENT_QUOTES, 'UTF-8')]));
        }

        header('location: '.rel_url('/consultation/pending'));
        exit();
    }

    /**
     * "Εκκρεμή Ραντεβού" -- every not-yet-converted, not-yet-cancelled
     * pending_appointments row whose own date hasn't already passed,
     * regardless of whether it was booked on /consultation/new or pulled
     * in from a Calendar-native event by bin/sync_google_calendar.php.
     * Secretary-level: viewing/editing/cancelling a phone booking never
     * needs real patient-record access.
     *
     * DATE(appointment_datetime) >= CURDATE() -- without this, a booking
     * nobody converted or cancelled by the end of its own day just sits
     * here indefinitely, mixed in with genuinely upcoming ones, since
     * neither converting nor cancelling happens automatically just
     * because the date passed. Compares by calendar day, not exact time
     * (NOW()), so today's own appointments stay visible all day
     * regardless of what time they were booked for -- only entries from
     * a fully past day (yesterday and older) drop off. Nothing is lost:
     * a stale entry moves down into "Προηγούμενα Ραντεβού" below
     * (getPastPendingAppointments(), which has no such cutoff) instead,
     * with its own reschedule action there.
     */
    function pending_appointments_list($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE)))return $errmsg;

        $pending = pendingAppointmentsClass::sgetAll(
            'converted_at IS NULL AND cancelled_at IS NULL AND DATE(appointment_datetime) >= CURDATE()',
            null
        );
        usort($pending, fn($a, $b) => strcmp($a->getappointment_datetime(), $b->getappointment_datetime()));

        // "Προηγούμενα Ραντεβού" is paged: page 1 is the last 7 days (from
        // midnight 7 days back), every page after it holds older entries,
        // newest first, $perPage at a time.
        global $Request;
        $get = isset($Request) ? $Request->getParams() : $_GET;
        $perPage = 25;
        $previousCutoff = date('Y-m-d 00:00:00', strtotime('-7 days'));
        $olderTotal = pendingAppointmentsClassEx::getPastPendingAppointmentsPage(null, $previousCutoff, 1)['total'];
        $previousPages = 1 + (int)ceil($olderTotal / $perPage);
        $previousPage = min(max(1, (int)($get['previous'] ?? 1)), $previousPages);
        $previousRows = $previousPage === 1
            ? pendingAppointmentsClassEx::getPastPendingAppointmentsPage($previousCutoff, null)['rows']
            : pendingAppointmentsClassEx::getPastPendingAppointmentsPage(null, $previousCutoff, $perPage, ($previousPage - 2) * $perPage)['rows'];
        $previousUrl = fn(int $n) => rel_url('/consultation/pending') . ($n > 1 ? '?previous=' . $n : '') . '#previous';

        return (Renderer::render("pending_appointments_list.zetem", [
            'pending' => $pending,
            // Every past pending_appointments row not cancelled -- newest
            // first, shown below the still-pending list above as a
            // "Προηγούμενα Ραντεβού" history section, including anything
            // that just dropped off the still-pending list above by date.
            // See pendingAppointmentsClassEx::getPastPendingAppointments()'s
            // own docblock for the full reasoning.
            'previous' => $previousRows,
            'previous_page' => $previousPage,
            'previous_pages' => $previousPages,
            'previous_older_total' => $olderTotal,
            'previous_prev_url' => $previousPage > 1 ? $previousUrl($previousPage - 1) : null,
            'previous_next_url' => $previousPage < $previousPages ? $previousUrl($previousPage + 1) : null,
            // Gates the per-row "Δημιουργία Φακέλου" button -- a
            // secretary-only account sees the list but not that action,
            // same permission split pending_appointment_convert()
            // enforces server-side (this is display-only, not the real
            // access check).
            'can_convert' => rbacClass::isPermitted(ZPMS_PERM_PATIENTS_NEW_PATIENT)
                && rbacClass::isPermitted(ZPMS_PERM_APPOINTMENT_EDIT),
        ]));
    }

    function pending_appointment_edit($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE)))return $errmsg;

        $pending = pendingAppointmentsClass::sgetById((int)$params['id']);
        if (!$pending || $pending->getconverted_at() !== null || $pending->getcancelled_at() !== null) {
            $kernel->addStatus('error', t('The entry was not found or has already been processed.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        return (Renderer::render("pending_appointment_edit.zetem", [
            'pending' => $pending,
            'booking_picker' => zpms_booking_picker_for_record($pending->getguid(), $pending->getappointment_datetime(), (int)$pending->getduration_minutes(),
                (string)$pending->getlocation(), 'appointment', [
                    'platform' => $pending->getremote_platform() ?: 'zoom', 'contact' => $pending->getremote_contact(), 'code' => $pending->getremote_code(),
                ]),
            'doctors' => zpms_pending_appointment_doctor_options(),
        ]));
    }

    function pending_appointment_edit_post($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        $pending = pendingAppointmentsClass::sgetById((int)$params['id']);
        if (!$pending || $pending->getconverted_at() !== null || $pending->getcancelled_at() !== null) {
            $kernel->addStatus('error', t('The entry was not found or has already been processed.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        // Editable here too (for correcting an initial mis-selection or a
        // Calendar-native row that never had one), same validation as the
        // booking screen -- but changing it here never re-sends the
        // notification email, only the initial booking on /consultation/new
        // does (see that handler's own comment).
        $assignedDoctor = zpms_resolve_assigned_doctor($_POST['appointment-user'] ?? null);

        // Moving or re-booking the slot (see zpms_booking_from_post()); a form
        // without the booking block keeps the plain date + location fields.
        $booking = zpms_booking_from_post($pending->getguid(), 'appointment', (string)($_POST['appointment-notes'] ?? ''));
        if ($booking['mode'] === 'error') {
            $kernel->addStatus('error', htmlspecialchars($booking['message'], ENT_QUOTES, 'UTF-8'));
            header('location: '.rel_url('/consultation/pending/'.$pending->getid().'/edit'));
            exit();
        }

        $oldDatetime = (string)$pending->getappointment_datetime();

        $pending->setpatient_name($_POST['patient-name']);
        $pending->setpatient_phone($_POST['patient-telephone'] ?? '');
        $pending->setpatient_amka($_POST['patient-amka'] ?? '');
        $pending->setpatient_email($_POST['patient-email'] ?? '');
        if ($booking['mode'] === 'ok') {
            $pending->setappointment_datetime($booking['datetime']);
            $pending->setlocation($booking['name']);
            $pending->setduration_minutes($booking['duration']);
            zpms_booking_apply_remote($pending, $booking['remote']);
        } else {
            $pending->setappointment_datetime(getDBformattime($_POST['appointment-date']));
            $pending->setlocation($_POST['appointment-location'] ?? '');
        }
        $pending->setassigned_user_id($assignedDoctor['id'] ?? null);
        $pending->setnotes($_POST['appointment-notes'] ?? '');
        $pending->update();
        // The note on the calendar follows the appointment's note, also when only the note changed.
        zpms_sched_set_note_for_ref(dbConnection::getConnection(), $pending->getguid(), (string)($_POST['appointment-notes'] ?? ''));
        zpms_audit('pending_updated', ['detail' => 'pending_id=' . (int)$pending->getid()]);

        zpms_pending_appointment_sync_to_calendar($pending);

        $kernel->addStatus('notice', t('The pending appointment was updated.'));

        // A moved date or time is sent to the assigned doctor again (nothing else
        // about the booking is: a changed name or note is not worth an email).
        if ($assignedDoctor && zpms_pending_time_changed($oldDatetime, $pending->getappointment_datetime())) {
            if (zpms_send_appointment_rescheduled_email($pending, $assignedDoctor, $oldDatetime)) {
                $kernel->addStatus('notice', t('@name was notified of the new time.', ['name' => htmlspecialchars($assignedDoctor['name'] ?: $assignedDoctor['uname'], ENT_QUOTES, 'UTF-8')]));
            } else {
                $kernel->addStatus('warning', t('The notification email could not be sent to @name.', ['name' => htmlspecialchars($assignedDoctor['name'] ?: $assignedDoctor['uname'], ENT_QUOTES, 'UTF-8')]));
            }
        }
        header('location: '.rel_url('/consultation/pending'));
        exit();
    }

    /**
     * Cancels a pending appointment with no patient record ever created
     * -- the caller cancelled, or (for a Calendar-native row) it was a
     * personal event that landed on the shared calendar by mistake.
     * Deletes the linked Calendar event too, if there is one, so
     * cancelling here doesn't leave a booking Calendar still shows.
     */
    function pending_appointment_delete($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PENDING_APPOINTMENTS_MANAGE)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        $pending = pendingAppointmentsClass::sgetById((int)$params['id']);
        if ($pending && $pending->getconverted_at() === null && $pending->getcancelled_at() === null) {
            if ($pending->getgoogle_event_id() !== null) {
                googleCalendarClass::deleteEvent($pending->getgoogle_event_id());
            }
            $pending->setcancelled_at(getDBtime());
            $pending->update();
            zpms_sched_release_slot($pending->getguid(), 'pending_id=' . (int)$pending->getid(), 'cancelled');
            zpms_audit('pending_cancelled', ['detail' => 'pending_id=' . (int)$pending->getid()]);
            $kernel->addStatus('notice', t('The appointment was cancelled.'));
        }

        header('location: '.rel_url('/consultation/pending'));
        exit();
    }

    /**
     * The patient showed up (or called to confirm) and the doctor wants
     * a real record -- pre-fills the same duplicate-name check
     * patient_new()/patient_new_check_name() already provide, so an
     * existing patient can be picked instead of creating a second record
     * for someone already on file.
     *
     * Also runs patientsClassEx::findMatchingPatient() (name, then AMKA,
     * then phone -- see that method's own docblock) against whatever the
     * pending booking's own fields hold, and pre-selects the match here
     * if one resolves, so the page opens already showing "this will
     * attach to <existing patient>" rather than making the doctor
     * manually re-search for someone the system can already identify
     * with confidence. pending_appointment_convert.zetem still lets the
     * doctor cancel this pre-selection (back to a blank/new-patient form)
     * or search again by hand for anything this exact-match check didn't
     * resolve.
     */
    function pending_appointment_convert($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_NEW_PATIENT)))return $errmsg;
        if(($errmsg = rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)))return $errmsg;

        $pending = pendingAppointmentsClass::sgetById((int)$params['id']);
        if (!$pending || $pending->getconverted_at() !== null || $pending->getcancelled_at() !== null) {
            $kernel->addStatus('error', t('The entry was not found or has already been processed.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        // Patients who may be this person (same AMKA, name, phone, or a rare
        // name word). The page lists them and asks before saving; a strong
        // match (AMKA or the full name) is selected to start with.
        $candidates = zpms_convert_candidates(
            (string)$pending->getpatient_name(),
            $pending->getpatient_amka(),
            $pending->getpatient_phone()
        );
        $selected = ($candidates && $candidates[0]['strong']) ? $candidates[0] : null;

        return (Renderer::render("pending_appointment_convert.zetem", [
            'pending' => $pending,
            'candidates' => $candidates,
            'candidates_json' => json_encode($candidates, JSON_UNESCAPED_UNICODE),
            'selected' => $selected,
            'booking_when' => date('d-m-Y H:i', strtotime((string)$pending->getappointment_datetime())),
        ]));
    }

    /**
     * patientsClassEx::findConversionCandidates() with places shown in the
     * current language and each patient's record address -- what the
     * convert page and its live check (/convert/candidates) display.
     */
    function zpms_convert_candidates(string $name, ?string $amka, ?string $phone): array {
        global $kernel;
        $labels = patientsClassEx::placeLabels($kernel->getCurrentLanguage());
        $why = [
            'amka' => t('Same AMKA'),
            'name' => t('Same name'),
            'phone' => t('Same telephone'),
            'similar_name' => t('Similar name'),
        ];
        $out = [];
        foreach (patientsClassEx::findConversionCandidates($name, $amka, $phone) as $c) {
            if ($c['last']) $c['last']['place'] = $labels[$c['last']['place']] ?? $c['last']['place'];
            $c['reason_labels'] = [];
            foreach ($c['reasons'] as $r) $c['reason_labels'][$r] = $why[$r] ?? $r;
            $c['age_label'] = $c['age'] !== null ? t('@age years old', ['age' => (int)$c['age']]) : '';
            $c['url'] = rel_url('/patient/' . $c['id'] . '/edit');
            unset($c['guid']);
            $out[] = $c;
        }
        return $out;
    }

    /** POST /consultation/pending/{id}/convert/candidates -- the convert page's live check as fields change. */
    function pending_appointment_convert_candidates($params) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (rbacClass::require(ZPMS_PERM_PATIENTS_NEW_PATIENT) || rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)) {
            http_response_code(401);
            echo json_encode(['candidates' => []]);
            exit();
        }
        if (!csrfClass::verifyRequest()) {
            http_response_code(400);
            echo json_encode(['candidates' => []]);
            exit();
        }
        $str = fn($k, $max) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
        echo json_encode(['candidates' => zpms_convert_candidates($str('patient-name', 200), $str('patient-amka', 32), $str('patient-telephone', 32))], JSON_UNESCAPED_UNICODE);
        exit();
    }

    function pending_appointment_convert_post($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_NEW_PATIENT)))return $errmsg;
        if(($errmsg = rbacClass::require(ZPMS_PERM_APPOINTMENT_EDIT)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        $pending = pendingAppointmentsClass::sgetById((int)$params['id']);
        if (!$pending || $pending->getconverted_at() !== null || $pending->getcancelled_at() !== null) {
            $kernel->addStatus('error', t('The entry was not found or has already been processed.'));
            header('location: '.rel_url('/consultation/pending'));
            exit();
        }

        $existingPatientId = trim((string)($_POST['existing-patient-id'] ?? ''));
        $attached = false;

        if ($existingPatientId !== '') {
            // The doctor chose this existing patient on the convert page and
            // confirmed it in its dialog (pending_appointment_convert.zetem).
            $pat = zpms_live_patient($existingPatientId);
            if (!$pat) {
                $kernel->addStatus('error', t('The selected patient was not found.'));
                header('location: '.rel_url('/consultation/pending/'.$pending->getid().'/convert'));
                exit();
            }
            $attached = true;
        } elseif (($_POST['confirm-new'] ?? '') !== '1'
            && zpms_convert_candidates((string)($_POST['patient-name'] ?? ''), $_POST['patient-amka'] ?? null, $_POST['patient-telephone'] ?? null)) {
            // Possible existing patients and no "this is a new patient"
            // answer (no JavaScript, or the details were changed): never
            // guess either way -- back to the page, which lists them.
            $kernel->addStatus('warning', t('Patients who may be the same person are already on file. Choose one, or confirm that this is a new patient.'));
            header('location: '.rel_url('/consultation/pending/'.$pending->getid().'/convert'));
            exit();
        } else {
            $pat = new patientsClass([
                'id' => null,
                'cuser' => $kernel->getUserName(),
                'cdate' => getDBtime(),
                'pname' => $_POST['patient-name'],
                'pdob' => getDBtime(),
                'pamka' => $_POST['patient-amka'] ?? '',
                'ptel' => $_POST['patient-telephone'] ?? '',
                'paddr' => '',
                'pemail' => $_POST['patient-email'] ?? '',
                'pnote' => '',
                'guid' => guid(),
            ]);
            $pat->insert();
            zpms_audit('patient_created', ['patient' => $pat, 'detail' => 'from_pending_id=' . (int)$pending->getid()]);
        }

        $app = new appointmentsClass([
            'id' => null,
            'cuser' => $kernel->getUserName(),
            'cdate' => getDBtime(),
            'adate' => $pending->getappointment_datetime(),
            'aplace' => $pending->getlocation() ?? '',
            'anote' => $pending->getnotes() ?? '',
            'atype' => 'appointment',
            'guid' => guid(),
            'pguid' => $pat->getguid(),
            'duration_minutes' => $pending->getduration_minutes(),
            'remote_platform' => $pending->getremote_platform(),
            'remote_contact' => $pending->getremote_contact(),
            'remote_code' => $pending->getremote_code(),
            'google_event_id' => $pending->getgoogle_event_id(),
            'google_synced_at' => $pending->getgoogle_event_id() !== null ? getDBtime() : null,
        ]);
        $app->insert();
        // The pending appointment's notes became this note: its tags are read now (web/note_tags.php).
        zpms_note_fields_sync_appointment($app);
        // The booked slot now belongs to the appointment made from the pending one.
        zpms_sched_reassign_ref(dbConnection::getConnection(), $pending->getguid(), $app->getguid());

        $pending->setconverted_at(getDBtime());
        $pending->setconverted_patient_id($pat->getid());
        $pending->setconverted_appointment_id($app->getid());
        $pending->update();
        zpms_audit('pending_converted', ['patient' => $pat, 'appointment_id' => $app->getid(), 'detail' => 'pending_id=' . (int)$pending->getid() . ($attached ? ' existing_patient' : ' new_patient')]);

        if ($attached) {
            $kernel->addStatus('notice', t('The appointment was added to the existing record of patient @name.', ['name' => zpms_bold($pat->getpname())]));
        } else {
            $kernel->addStatus('notice', t('A record and an appointment were created for patient @name.', ['name' => zpms_bold($pat->getpname())]));
        }

        header('location: '.rel_url('/patient/'.$pat->getid().'/edit'));
        exit();
    }


    /** The first line of a multi-line note (leading blank lines skipped), trimmed. */
    function zpms_first_line(string $text): string {
        foreach (preg_split('/\R/u', $text) as $line) {
            if (trim($line) !== '') return trim($line);
        }
        return '';
    }

    function settings($params) {
        global $kernel;

        // Clinics/Doctors reference-data management (below) is a distinct
        // capability from the day-to-day patients-new-patient permission --
        // it used to reuse that permission, which meant any staff who could
        // register a new patient could also edit clinic/doctor reference
        // data. Gated on its own settings-manage permission now (see
        // bin/migrate_roles.php's role seed data).
        if(($errmsg = rbacClass::require(ZPMS_PERM_SETTINGS_MANAGE)))return $errmsg;

        // $dbclinics = formsClass::getForm('clinics');
        // $dbdoctors = formsClass::getForm('doctors');

        $scheduleSetup = zpms_sched_setup_model(dbConnection::getConnection());

        return Renderer::render('settings.zetem', [
            // 'view_add' -- each yaml's compact one-button form view, shown
            // inline under its table (settings.zetem). The full view
            // (Αποθήκευση/Επαναφορά/Άκυρο) stays the default for the row
            // edit pages.
            'clinics_table' => formsClass::renderFormResults('clinics'),
            'clinics' => formsClass::renderForm('clinics', 'view_add'),

            // Default view (table_extended): name and specialty. The
            // name-only 'table_short' view used here before meant a
            // specialty entered in the add form was never shown anywhere.
            'doctors_table' => formsClass::renderFormResults('doctors'),
            'doctors' => formsClass::renderForm('doctors', 'view_add'),

            // A settings-manage holder doesn't necessarily also have
            // users-manage (deliberately not granted to doctor or
            // maintenance by default -- see ZEUSFW_PERM_MANAGE_USERS's own
            // comment in zeusfw's core/lib/Rbac.php), so this link is only
            // shown when the current user actually has it, rather than to
            // everyone who can reach this page at all.
            'show_user_management' => rbacClass::isPermitted(ZEUSFW_PERM_MANAGE_USERS),

            // SMTP settings for the appointment-assignment notification
            // email -- see README.md, "Appointment email notifications".
            // null on an un-migrated database (bin/migrate_appointment_email.php
            // not run yet); settings.zetem shows a plain notice instead of
            // the form in that case, same "optional integration, never a
            // fatal error" convention as $calendar_enabled above.
            'mail_settings' => zpms_mail_settings(),

            // Appointment schedule setup (locations on/off, weekly pattern, travel
            // times) -- null on an install without the schedule tables.
            'schedule_setup' => $scheduleSetup,
            'schedule_setup_json' => $scheduleSetup ? json_encode($scheduleSetup, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) : '{}',
            'can_edit_schedule' => rbacClass::isPermitted(ZPMS_PERM_SCHEDULE_MANAGE),
        ]);

    }

    /**
     * Ρυθμίσεις -> Email -> save. Singleton row (id=1, created by
     * bin/migrate_appointment_email.php), always UPDATEd, never inserted
     * here -- same convention as apyweb's own save_mail_settings action.
     */
    function settings_mail_save($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_SETTINGS_MANAGE)))return $errmsg;

        if(!csrfClass::verifyRequest()) {
            $kernel->addStatus('error', t('Invalid security token (CSRF). Please try again.'));
            header('location: '.rel_url('/settings'));
            exit();
        }

        $settings = zpms_mail_settings();
        if (!$settings) {
            $kernel->addStatus('error', t('The email settings table does not exist yet -- run bin/migrate_appointment_email.php.'));
            header('location: '.rel_url('/settings'));
            exit();
        }

        $encryption = $_POST['smtp_encryption'] ?? 'tls';
        if (!in_array($encryption, ['none', 'tls', 'ssl'], true)) {
            $encryption = 'tls';
        }

        // Which settings this save changes (names only, never the values,
        // and never the password itself) -- for the audit log.
        $mailAuditFields = ['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'from_email', 'from_name'];
        $mailBefore = [];
        foreach ($mailAuditFields as $f) { $mailBefore[$f] = (string)$settings->{'get' . $f}(); }

        $settings->setsmtp_host(trim($_POST['smtp_host'] ?? '') ?: null);
        $settings->setsmtp_port(trim($_POST['smtp_port'] ?? '') !== '' ? (int)$_POST['smtp_port'] : null);
        $settings->setsmtp_encryption($encryption);
        $settings->setsmtp_username(trim($_POST['smtp_username'] ?? '') ?: null);
        $settings->setfrom_email(trim($_POST['from_email'] ?? '') ?: null);
        $settings->setfrom_name(trim($_POST['from_name'] ?? '') ?: null);

        // A blank password submission means "leave it as it is", not
        // "clear it" -- the field is never pre-filled with the stored
        // value (see settings.zetem), so re-saving the host after a typo
        // must not silently wipe a working password. $settings already
        // holds the current stored password (loaded by zpms_mail_settings()
        // above), so simply not calling setsmtp_password() here leaves it
        // untouched in the UPDATE below.
        if (trim($_POST['smtp_password'] ?? '') !== '') {
            $settings->setsmtp_password($_POST['smtp_password']);
        }

        $settings->update();

        $mailChanged = [];
        foreach ($mailAuditFields as $f) {
            if ((string)$settings->{'get' . $f}() !== $mailBefore[$f]) $mailChanged[] = $f;
        }
        if (trim($_POST['smtp_password'] ?? '') !== '') $mailChanged[] = 'smtp_password';
        zpms_audit('mail_settings_updated', ['detail' => zpms_audit_fields($mailChanged)]);

        $kernel->addStatus('notice', t('The email settings were saved.'));
        header('location: '.rel_url('/settings'));
        exit();
    }


    // AJAX callback for updating patient info data
    function ajax_update_patient_info($params) {
        global $kernel;

        if(($errmsg = rbacClass::require(ZPMS_PERM_PATIENTS_EDIT_PATIENT)))return $errmsg;

        $pat = zpms_live_patient($params['id']);
        if (!$pat) {
            zpms_patient_not_found();
        }

        $pat->loadFields([
            'cuser' => $kernel->getUserName(),
            'cdate' => getDBtime(),
            'pname' => $_POST['patient-name'],
            'pdob' => getDBformattime($_POST['patient-dob']),
            'pamka' => $_POST['patient-amka'],
            'ptel' => $_POST['patient-telephone'],
            'paddr' => $_POST['patient-address'],
            'pemail' => $_POST['patient-email'],
            'pnote' => $_POST['patient-note']
        ]);

        // save this final request for after debugging
        // $pat->update();

        error_log('\najax update_patient_info: note: ' . $_POST['patients-note']);
        return ("OK");
    }

    function app_generate_qr($params) {
        // echopre(print_r($_SERVER, 1));

        if(($_SERVER['REQUEST_METHOD'] === "GET") || (!strlen($_POST['qrtext']))) {
            return Renderer::render('genqr.zetem', []);

        } else {
            if(($err = csrfClass::requireValid()))return $err;

            // echopre("qrtext: " . $_POST['qrtext']);
            // POST method

            // Previously built as a raw shell string with $_POST values
            // interpolated directly into it -- classic command injection
            // (e.g. a crafted imagetype value could run arbitrary shell
            // commands). Fixed two ways: every option is validated
            // against the exact choices genqr.zetem's <select> elements
            // offer, falling back to that field's own default on
            // anything else, and the command itself is invoked via
            // proc_open() with an argument array -- matching docarc's
            // docarc_generate_qr_png() -- so argv reaches qrencode
            // directly with no shell ever parsing these values,
            // regardless of what's in them.
            $allowedImageTypes = ['png', 'svg'];
            $allowedDpi = ['75', '100', '150', '200', '300', '600'];
            $allowedMargins = ['1', '2', '3', '4', '5', '6'];
            $allowedErrorCorrection = ['L', 'M', 'Q', 'H'];

            $imagetype = in_array($_POST['imagetype'] ?? '', $allowedImageTypes, true) ? $_POST['imagetype'] : 'png';
            $imagedpi = in_array($_POST['imagedpi'] ?? '', $allowedDpi, true) ? $_POST['imagedpi'] : '150';
            $margins = in_array($_POST['margins'] ?? '', $allowedMargins, true) ? $_POST['margins'] : '3';
            $errorcorrection = in_array($_POST['errorcorrection'] ?? '', $allowedErrorCorrection, true) ? $_POST['errorcorrection'] : 'Q';

            // Fixed string, no user input involved -- but shelling out for
            // a plain glob+delete is unnecessary, so this no longer does
            // either. array_map('unlink', ...) over glob()'s own matches
            // already only touches files that exist, same as -f's
            // "don't error on missing" behavior.
            array_map('unlink', glob('cache/qr-*') ?: []);
            $file = tempnam('cache', 'qr-image-');
            $str = tempnam('cache', 'qr-text-');
            $filename = array_reverse( explode('/', $file) )[0];
            // echopre("file: $file <br>filename: $filename <br> str: $str");
            // $file = 'cache/qr-image';
            // $str = 'cache/qr-text';

            file_put_contents($str, $_POST['qrtext']);

            $command = ['qrencode', '--type=' . $imagetype, '--level=' . $errorcorrection, '--dpi=' . $imagedpi, '--margin=' . $margins, '-r', $str, '-o', $file];
            echopre(print_r($command, 1));

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open($command, $descriptors, $pipes);
            if(is_resource($process)) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                // echopre("qrencode exit code: $exitCode, stderr: $stderr");
            }

            return Renderer::render('genqr.zetem', ['qrimage' => $filename,'qrtext' => $_POST['qrtext']]);
        }
    }


function clinics_edit($params) {
    // echopre("Edit clinics");

    // This route previously had no permission check at all -- anyone who
    // could reach /apps/edit_clinics (no menu link, but reachable directly)
    // got the clinics management form with zero auth. Same settings-manage
    // permission as settings() above, which renders the same form.
    if(($errmsg = rbacClass::require(ZPMS_PERM_SETTINGS_MANAGE)))return $errmsg;

    $dbForm = formsClass::renderForm('clinics');
    // $dbForm = formsClass::renderForm('operations');

    return $dbForm;
}


// Row-action button `handler:` resolvers (table_view -> buttons: ->
// handler:, doctors.yaml/clinics.yaml) -- each is called per row at
// render time with that row's guid/fields (core/lib/FormElement.php's
// generateHTMLTableRowButton(), zeusfw) and returns the URL to bake into
// that row's rendered button. Their only job is picking the URL; the
// routes they point at (webforms_delete/clinics_row_edit,
// config/settings.info.yaml) do the actual work.
function doctors_delete_url($guid, $fields) {
    return rel_url('/webform/delete/doctors/' . $guid);
}

function clinics_delete_url($guid, $fields) {
    return rel_url('/webform/delete/clinics/' . $guid);
}

function clinics_edit_url($guid, $fields) {
    return rel_url('/clinics/' . $guid . '/edit');
}

// GET /clinics/{guid}/edit -- loads the clinic by guid and renders the
// same 'clinics' webform clinics_edit()/settings() already use, prefilled
// with that row's real values via renderForm()'s $default_values param.
// 'row_guid' (clinics.yaml's form.inputs/form_view -- a hidden field,
// never shown) carries the row's own guid back on submit, which is what
// tells formsClass::storeFormResults() (zeusfw) to update this existing
// row instead of inserting a new one.
function clinics_row_edit($params) {
    if(($errmsg = rbacClass::require(ZPMS_PERM_SETTINGS_MANAGE)))return $errmsg;

    $rows = clinicsClass::sgetAllFilter('clinics', ['guid' => $params['guid']]);
    $clinic = $rows[0] ?? null;
    if(!$clinic) return error_404();

    return formsClass::renderForm('clinics', null, [
        'clinic_name' => $clinic->getclinic_name(),
        'row_guid' => $clinic->getguid(),
    ]);
}
