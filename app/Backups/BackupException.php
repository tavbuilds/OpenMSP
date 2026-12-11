<?php

namespace App\Backups;

use RuntimeException;

/** A step of a backup, restore or download that cannot go on. */
class BackupException extends RuntimeException {}
