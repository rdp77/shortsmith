<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** A setting is missing or wrong. The site owner has to fix it, so it is not a bug in the plugin. */
class Config_Error extends \RuntimeException {}
