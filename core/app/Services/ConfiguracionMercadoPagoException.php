<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/** Configuración de cobro incompleta o incoherente (nunca incluye valores de credenciales). */
final class ConfiguracionMercadoPagoException extends RuntimeException {}
