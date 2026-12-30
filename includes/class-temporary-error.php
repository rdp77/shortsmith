<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** A service could not be reached or was too slow. It usually works later. */
class Temporary_Error extends \RuntimeException {}
