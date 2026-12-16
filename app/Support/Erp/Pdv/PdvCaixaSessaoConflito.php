<?php

namespace App\Support\Erp\Pdv;

use RuntimeException;

/** Abertura ou importação impedida sem alterar sessões já existentes. */
final class PdvCaixaSessaoConflito extends RuntimeException
{
}
