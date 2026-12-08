<?php
// Global helper functions. This file is the single entry point
// composer's "files" autoload (and Bootstrap::loadHelpers()) loads;
// the helpers themselves live in topic files next to it. Add new
// helpers to the matching topic file, guarded by function_exists().

// The Event dispatcher is a global (non-namespaced) class, so composer's
// PSR-4 autoloader cannot find it; load it alongside these helpers.
require_once __DIR__ . '/../Core/Event.php';

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/login_throttle.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/seo.php';
