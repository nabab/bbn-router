<?php

/**
 * This file deals with all the requests (users and API calls).
 *
 * Long description for file (if any)...
 *
 * - It should be auto-generated
 * - All these constants are mandatory.
 * - Deleting a line might crash the app.
 *
 * @category   CategoryName
 *
 * @author     Thomas Nabet <thomas.nabet@gmail.com>
 * @copyright  2008-2020 BBN Solutions
 * @license    http://www.php.net/license/3_01.txt  PHP License 3.01
 *
 * @version    SVN: $Id$
 *
 * @see       http://pear.php.net/package/PackageName
 * @see        mvc
 */

while (!is_file('../data/.bbn/state.json')) {
  sleep(1);
}

$stateJson = json_decode(file_get_contents('../data/.bbn/state.json'), true);
if (defined('BBN_DATABASE') && empty($stateJson['db'])) {
  exit("Wait...");
}

[$bbn, $routes, $cfg] = include_once __DIR__.'/bootstrap.php';

set_error_handler('\\bbn\\X::logError', E_ALL);
set_exception_handler('\\bbn\\X::logException');
/** @var stdClass $bbn */
bbn\X::log('Frankenrouter loaded', 'frankenrouter');
// The current PID, is it unique?
define('BBN_PID', getmypid());
$workerId = bin2hex(random_bytes(3));
$lastExec = time();
$currentUrl = null;
$handler = static function() use (&$routes, &$bbn, &$cfg, &$lastExec): void {
  try {
    bbn\X::log("Entered in the handler: PID=" . getmypid(), 'frankenrouter-run');
    if (!is_file('../data/.bbn/state.json')) {
      bbn\X::log('State file not found', 'frankenrouter-run');
      exit("Wait...");
    }

    $stateJson = file_get_contents('../data/.bbn/state.json');
    $state = json_decode($stateJson, true);
    if (empty($state)) {
      bbn\X::log('State file is empty', 'frankenrouter-run');
      exit("Wait...");
    }

    if (defined('BBN_DATABASE') && empty($state['db'])) {
      bbn\X::log('DB Down at start of request', 'frankenrouter-run');
      exit("Wait...");
    }

    if (empty($state['cache'])) {
      bbn\X::log('Cache Down at start of request', 'frankenrouter-run');
      exit("...");
    }

    if (isset($bbn->mvc)) {
      throw new Exception('MVC already set at start of request');
    }

    /** @var bbn\Cache The cache engine */
    try {
      $cache = bbn\Cache::getEngine();
    }
    catch (Exception $e) {
      bbn\X::log('Cache Down at start of request', 'frankenrouter-run');
      exit("...");
    }

    $now = time();
    if (!isset($bbn->db)) {
      if (!defined('BBN_DATABASE')) {
        // No database
        $bbn->db = false;
      }
      else {
        $lastException = null;
        // Database
        try {
          $bbn->db = new bbn\Db();
        }
        catch (Exception $e) {
          unset($bbn->db);
          $lastException = $e;
        }

        if (!$bbn->db || !$bbn->db->check()) {
          throw $lastException ?: new Exception('Database connection failed without exception');
        }

        $bbn->db->setTimezone(constant('BBN_TIMEZONE'));
      }
    }
    if ($bbn->db && !$bbn->db->check()) {
      $bbn->db->reconnect();
      bbn\X::log('reconnection? ' . $bbn->db->check(), 'db-error');
    }
    elseif ($bbn->db && ($now - $lastExec > 10)) {
      if ($bbn->db->ping()) {
        $lastExec = $now;
      }
      else {
        $bbn->db->reconnect();
        bbn\X::log('reconnection2? ' . $bbn->db->check(), 'db-error');
      }
    }

    if (!$bbn->db->check() || !$bbn->db->ping()) {
      bbn\X::log('DB Down after reconnect', 'db-error');
      $bbn->db->flush();
      $bbn->db->close();
      unset($bbn->db);
      exit(0);
    }
    else {
      $lastExec = $now;
    }

    if (isset($bbn->session)) {
      $bbn->session->destruct();
    }

    $bbn->mvc = new bbn\Mvc($bbn->db, $routes);

    foreach ($routes['root'] as $url => $plugin) {
      if (!empty($plugin['static'])) {
        $bbn->mvc->addStaticRoute(...array_map(fn($a): string => $url . '/' . $a, $plugin['static']));
      }
    }

    /** @todo Make it depend of a constant from settings */
    bbn\Mvc::setDbInController(true);

    // Setting up options
    if (defined('BBN_OPTIONS') && ($optCls = constant('BBN_OPTIONS'))) {
      $optCls = is_string($optCls) && class_exists($optCls) ? $optCls : '\\bbn\\Appui\\Option';
      $bbn->mvc->addInc('options', new $optCls($bbn->db));
    }


    // Loading users scripts before session is set (but it is started)
    if ($cfg['files']['custom1']) {
      include_once '../cfg/custom1.php';
    }


    if (!$bbn->db->check()) {
      bbn\X::log('DB Down at start of request', 'frankenrouter-run');
      exit(0);
    }
    // CLI
    if (!$bbn->mvc->isStaticRoute()) {
      if ($cfg['files']['session']) {
        $default = file_get_contents('../cfg/session.json');
        if ($default && ($default = json_decode($default, true))) {
          $defaults = array_merge($bbn->vars['default_session'], $default);
        }
      }

      if (empty($defaults)) {
        $defaults = $bbn->vars['default_session'];
      }

      if (defined('BBN_USER') && ($userCls = constant('BBN_USER'))) {
        $sessCls = defined('BBN_SESSION') ? constant('BBN_SESSION') : '\\bbn\\User\\Session';
        if (!session_id() && defined("BBN_NO_REDIS")) {
          session_save_path($bbn->mvc->tmpPath() . 'sessions');
        }

        if (isset($bbn->session)) {
          $bbn->session->destruct();
        }

        $bbn->session = new $sessCls($defaults);
        $bbn->mvc->addInc('session', $bbn->session);
        $userCls = is_string($userCls) && class_exists($userCls) ? $userCls : '\\bbn\\User';
        $bbn->mvc->addInc('user', new $userCls($bbn->db));
        if (defined('BBN_CACHE_ENGINE') && (constant('BBN_CACHE_ENGINE') === 'redis')) {
          $redis = $cache->getObj();
          $bbn->mvc->inc->user->on('connect', function($ev) use ($redis) {
            bbn\X::log('connect', 'user');
            bbn\User\Live::userConnect($redis, $ev->getTarget());
          });
          $bbn->mvc->inc->user->on('activity', function($ev) use ($redis) {
            bbn\X::log('activity', 'user');
            bbn\User\Live::userActivity($redis, $ev->getTarget());
          });
          $bbn->mvc->inc->user->on('disconnect', function($ev) use ($redis) {
            bbn\X::log('disconnect', 'user');
            bbn\User\Live::userDisconnect($redis, $ev->getTarget());
          });
        }
        $bbn->mvc->inc->user->init($bbn->mvc->getPost());

        if (defined('BBN_PREFERENCES') && ($prefCls = constant('BBN_PREFERENCES'))) {
          $prefCls = is_string($prefCls) && class_exists($prefCls) ? $prefCls : '\\bbn\\User\\Preferences';
          $bbn->mvc->addInc('pref', new $prefCls($bbn->db));
        }

        if (defined('BBN_PERMISSIONS') && ($permCls = constant('BBN_PERMISSIONS'))) {
          $permCls = is_string($permCls) && class_exists($permCls) ? $permCls : '\\bbn\\User\\Permissions';
          $bbn->mvc->addInc('perm', new $permCls($bbn->db, $routes));
        }

        if (defined('BBN_HISTORY') && ($histCls = constant('BBN_HISTORY'))) {
          $histCls = is_string($histCls) && class_exists($histCls) ? $histCls : '\\bbn\\Appui\\History';
          $histCls::init(
            $bbn->db,
            // User
            ['user' => $bbn->mvc->inc->user->getId() ?: (defined('BBN_EXTERNAL_USER_ID') ? constant('BBN_EXTERNAL_USER_ID') : null)],
          );
        }
      }

      if ($cfg['files']['custom2']) {
        include_once '../cfg/custom2.php';
      }
    }

    if (constant('BBN_IS_DEV')) {
      // Warning becomes exception in dev

      // Adding profiling if true or is current url or starts like url if finishes with a *
      /** @var bool Becomes profiler object if profiling is activated */
      $profiler = false;
      $prof = defined('BBN_PROFILING') ? constant('BBN_PROFILING') : false;
      if (($prof === true)
        || (is_string($prof)
          && (($bbn->mvc->getUrl() === $prof)
            || ((substr($prof, -1) === '*')
              && (strpos($bbn->mvc->getUrl(), substr($prof, 0, -1)) === 0)
            )
          )
        )
      ) {
        $profiler = new bbn\Appui\Profiler($bbn->db);
        $profiler->start();
      }
    }

    bbn\X::log("Before routing: PID=" . getmypid(), 'frankenrouter-run');
    // Routing
    if ($bbn->mvc->check()) {
      // Executing
      $bbn->mvc->process();
      /** @todo Why custom3 not in cli?? */
      if ($cfg['files']['custom3']) {
        include('../cfg/custom3.php');
      }
    }

    if (!empty($profiler)) {
      $profiler->finish($bbn->mvc);
    }

    // Outputs the result
    $bbn->mvc->output();


    /*
    if ($bbn->mvc->getConstant('mvc_id') && isset($bbn->db)) {
      $bbn->db->update(
        'bbn_mvc_logs',
        [
          'duration' => round($bbn->mvc->getTimer()->stop($bbn->mvc->getConstant('mvc_id')) * 1000),
        ],
        [
          'id' => $bbn->mvc->getConstant('mvc_id')
        ]
      );
    }*/
  }
  finally {
    if (isset($cache)) {
      $cache->clearLocalCache();
    }
    if (isset($bbn->mvc)) {
      foreach (['perm', 'pref', 'user', 'options'] as $key) {
        if (isset($bbn->mvc->inc->$key)) {
          $bbn->mvc->inc->$key->destruct();
          $bbn->mvc->inc->$key = null;
        }
      }
  
      $bbn->mvc->destruct();
      unset($bbn->mvc);
    }
  
    if (isset($bbn->session)) {
      $bbn->session->destruct();
    }

    if (isset($bbn->db)) {
      $bbn->db->flush();
    }

    gc_collect_cycles();
  }

};
bbn\X::log('Frankenrouter PID boot: ' . getmypid(), 'frankenrouter-run');

$i = 0;

while (frankenphp_handle_request($handler)) {
  $i++;
  bbn\X::log("Request #{$i} handled by worker $workerId" , 'frankenrouter-run');
}

bbn\X::log("Worker $workerId PID=" . getmypid() . " exiting after handling $i requests", 'frankenrouter-run');
