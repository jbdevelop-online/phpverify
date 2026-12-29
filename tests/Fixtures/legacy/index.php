<?php
// Front controller of an application without namespaces, Composer or strict types.
error_reporting(E_ALL & ~E_NOTICE);
define('APP_ROOT', dirname(__FILE__));
require_once APP_ROOT . '/includes/functions.inc.php';
include APP_ROOT . "/includes/" . 'class.price.php';

function app_autoload($class)
{
    $file = APP_ROOT . '/lib/' . str_replace('_', '/', $class) . '.php';
    if (file_exists($file)) {
        require $file;
    }
}
spl_autoload_register('app_autoload');

$page = isset($_GET['page']) ? $_GET['page'] : 'orders';
$title = 'Orders';
if ($page == 'orders'):
    extract(array('rows' => array()));
    include 'templates/list.php';
else:
    header('HTTP/1.0 404 Not Found');
endif;
