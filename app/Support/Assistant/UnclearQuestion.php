<?php

namespace App\Support\Assistant;

use Exception;

/** A question of the assistant that cannot be answered as it is. What it says goes back to the program, and from there to the person. */
class UnclearQuestion extends Exception {}
