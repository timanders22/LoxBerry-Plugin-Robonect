<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Rasenmäher (Robonect)',
    'bibliothek' => 'html/mower_lib.php',
    'lage' => 'mo_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('mower.json' => '.backup.json'),
    'vorher' => function () { mo_nur_lesen(true); },
);
