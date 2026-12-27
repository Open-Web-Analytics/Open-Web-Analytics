<?php

/**
 * OWA Comand Line Interface (CLI)
 */

// Ensure we are being called as a CLI process before any other processing.
// CliInvocation has no dependencies of its own, so requiring it here does not
// start OWA for a caller that is about to be turned away. See that class for
// why argc alone is not enough to tell a shell invocation from a request.
require_once(__DIR__ . '/Core/CliInvocation.php');

define('OWA_CLI', \OWA\Core\CliInvocation::detect(php_sapi_name(), $_SERVER));

if (!OWA_CLI)
{
    // Fail with 404 if called over HTTP so it looks like the script
    // just doesn't exist.
    if (isset($_SERVER['SERVER_PROTOCOL'])) {
        require_once(__DIR__ . '/Core/Response.php');
        \OWA\Core\Response::current()->setStatus(404)->emit();
    }
    exit();
}

// Never as root unless asked (CliInvocation::rootRefusal()): before anything
// loads, the updater's preboot included, which can boot a release.
$owa_root_refusal = \OWA\Core\CliInvocation::rootRefusal(
    function_exists('posix_geteuid') ? posix_geteuid() : -1,
    (array) ($_SERVER['argv'] ?? []),
    getenv('OWA_CLI_ALLOW_ROOT'),
    function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) @fileowner(__DIR__ . '/owa.php'))['name'] ?? '') : ''
);

if ($owa_root_refusal !== null) {
    fwrite(STDERR, $owa_root_refusal . "\n");
    exit(2);
}

unset($owa_root_refusal);

// --quiet and --verbose: how much goes to STDERR, and whether the command's own
// output is printed (CliInvocation::verbosity()).
$owa_verbosity = \OWA\Core\CliInvocation::verbosity((array) ($_SERVER['argv'] ?? []));

if ($owa_verbosity === null) {
    fwrite(STDERR, "--quiet and --verbose cannot be given together. Nothing was done.\n");
    exit(2);
}

define('OWA_CLI_VERBOSITY', $owa_verbosity);
unset($owa_verbosity);

// Automatic updates (updater.php `preboot`), before any OWA file loads: an
// install the marker says is under way is waited for, put back, or finished.
// Finishing boots the new release and runs Finish before the command.
// $owa_running, taken first, is held until this run ends: an install copies
// only once no other run of cli.php holds it (updater.php `running`).
// Mid-copy, the updater.php beside a new cli.php may be one without it.
$owa_updater = require __DIR__ . '/updater.php';
$owa_running = isset($owa_updater['running']) ? $owa_updater['running'](__DIR__) : null;
$owa_update  = $owa_updater['preboot'](__DIR__, (array) ($_SERVER['argv'] ?? []));
unset($owa_updater);

if (is_int($owa_update)) {
    exit($owa_update);
}

require_once(__DIR__ . '/owa.php');

if (is_array($owa_update)) {
    $owa = new owa(['request_type' => 'cli']);
    \OWA\Module\Base\Classes\AutoUpdate\Finish::run($owa, $owa_update['finish'], $owa_update['hold']);
}

unset($owa_update);

// Parse the command line. See Lib::parseCliArgs() for the accepted forms.
$params = \OWA\Core\Lib::parseCliArgs($_SERVER['argv'] ?? []);

// Exit codes: 0 done, 1 the command failed, 2 the command line is wrong. Before
// this, updater.php `preboot` exits 75 while an install runs, and 1 when
// putting a release back failed or the marker cannot be read.
if (!is_array($params)) {
    fwrite(STDERR, $params . "\n");
    exit(2);
}

unset($params['action']);
unset($params['do']);
unset($params['allow-root']);
unset($params['quiet']);
unset($params['verbose']);
if (empty($params['cmd'])) {
    fwrite(STDERR, "Missing a command argument: cmd=<command>\n");
    exit(2);
}

// A command that answers from the code alone runs here, and OWA is never
// booted: no owa-config.php, no database, any server role
// (Controller\Cli::needsBoot(), Core\CliWithoutBoot). Every other command
// carries on below.
$without_boot = \OWA\Core\CliWithoutBoot::commandClass((string) $params['cmd']);

if ($without_boot) {

    $undeclared = \OWA\Core\Controller\Cli::undeclaredArguments($without_boot, $params);

    if ($undeclared) {
        fwrite(STDERR, sprintf("cmd=%s does not take %s. Nothing was done.\n",
            $params['cmd'], implode(', ', $undeclared)));
        exit(2);
    }

    $refused = \OWA\Core\Controller\Cli::argumentProblem($without_boot, $params);

    if ($refused !== null) {
        fwrite(STDERR, $refused . "\n");
        exit(2);
    }

    exit((int) $without_boot::runWithoutBoot($params));
}

// Initialize owa
$config = [

    'request_type' => 'cli'
];

$owa = $owa ?? new owa( $config );

// A failed install leaves its error in last-failure.json; the notices it calls
// for are raised once each, by whichever booted run comes next.
\OWA\Module\Base\Classes\AutoUpdate\InstallNotices::fromDisk();

if ( $owa->isEndpointEnabled( basename( __FILE__ ) ) ) {

    // An admin with no user_id. A login name here would reach nonces
    // and anything stored per user.
    $owa->setCurrentUser('admin');
    // run controller or view and echo page content
    $s = \OWA\Core\CoreAPI::serviceSingleton();
    $s->loadCliCommands();

    $cmd = $s->getCliCommandClass($params['cmd']);

    // An earlier name of a renamed command runs it, and says so on stderr, as a refused one does.
    if ($cmd && isset(\OWA\Core\Controller\Cli::ALIASES[$params['cmd']])) {
        fwrite(STDERR, sprintf("cmd=%s is now cmd=%s; the old name still works.\n",
            $params['cmd'], \OWA\Core\Controller\Cli::ALIASES[$params['cmd']]));
        $params['cmd'] = \OWA\Core\Controller\Cli::ALIASES[$params['cmd']];
    }

    // A command runs only on the roles it names (Controller\Cli::serverRoles()).
    $refused = $cmd ? \OWA\Core\ServerRole::current()->commandProblem($params['cmd'], $cmd) : null;

    // A command takes only the arguments its usage() declares.
    $map        = $cmd ? $s->getMapValue('actions', $cmd) : null;
    $undeclared = is_array($map) && !empty($map['class_name'])
        ? \OWA\Core\Controller\Cli::undeclaredArguments($map['class_name'], $params)
        : [];

    $renamed = \OWA\Core\Controller\Cli::RENAMED;

    if (!$cmd && isset($renamed[$params['cmd']])) {
        fwrite(STDERR, sprintf("cmd=%s is now cmd=%s.\n", $params['cmd'], $renamed[$params['cmd']]));
        $exit_code = 2;
    } elseif (!$cmd) {
        fwrite(STDERR, sprintf("No command named \"%s\".\n", $params['cmd']));
        $exit_code = 2;
    } elseif ($refused) {
        \OWA\Core\ServerRole::refuse('cli', ['status' => 404, 'message' => $refused]);
    } elseif ($undeclared) {
        fwrite(STDERR, sprintf("cmd=%s does not take %s. Nothing was done.\n",
            $params['cmd'], implode(', ', $undeclared)));
        $exit_code = 2;
    } else {
        // Weak secrets do not stop a command (cmd=reset-secrets fixes them), but are said.
        $warning = \OWA\Core\ServerRole::secretsWarning($params['cmd']);
        if ($warning !== null) {
            fwrite(STDERR, 'OWA: ' . $warning . "\n");
        }
        if (is_array($map) && !empty($map['class_name']) && method_exists($map['class_name'], 'defaultConsoleLevel')) {
            \OWA\Core\CoreAPI::errorSingleton()->setConsoleDefault($map['class_name']::defaultConsoleLevel());
        }
        $params['do'] = $cmd;
        echo $owa->handleRequest($params);
        $exit_code = \OWA\Core\Controller\Cli::$exit_code;
    }

}

// An install cmd=core-update or cmd=core-install proved: the copy, last, once the
// command and every job have finished. It exits (Classes\AutoUpdate\Install).
\OWA\Module\Base\Classes\AutoUpdate\Install::run($owa_running);

if (!empty($exit_code)) {
    exit($exit_code);
}
