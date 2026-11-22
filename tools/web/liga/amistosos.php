<?php
/* A página dos amistosos virou o Host Manual (host-manual.php): links antigos vão para lá. */
header('Location: host-manual.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
