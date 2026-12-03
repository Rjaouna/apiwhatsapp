<?php

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
$_SERVER['KERNEL_CLASS'] = Kernel::class;
date_default_timezone_set('UTC');

