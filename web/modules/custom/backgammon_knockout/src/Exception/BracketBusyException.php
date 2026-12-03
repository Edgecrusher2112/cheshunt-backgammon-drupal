<?php

namespace Drupal\backgammon_knockout\Exception;

/** A temporary tournament-lock conflict which can safely be retried. */
class BracketBusyException extends \RuntimeException {}
