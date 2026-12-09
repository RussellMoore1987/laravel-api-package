<?php

namespace CoreIntegration\LaravelApi\Exceptions;

use LogicException;

/** The package configuration (or a developer-supplied class) is invalid. Never shown to clients. */
class InvalidConfigurationException extends LogicException {}
