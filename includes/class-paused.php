<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Thrown in the middle of a video when the request ran long enough: the finished languages are stored, the rest continues in a new request. */
class Paused extends \RuntimeException {}
