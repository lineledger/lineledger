<?php

namespace Tests\Support\Upgrade;

use RuntimeException;

/** The process was killed, as far as a test is concerned. */
final class Killed extends RuntimeException {}
