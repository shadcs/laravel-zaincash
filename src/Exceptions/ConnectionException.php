<?php

namespace Ferga\ZainCash\Exceptions;

/**
 * ZainCash could not be reached (DNS, TLS, timeout). The request may still
 * have been processed: check with inquiry() before trying again.
 */
class ConnectionException extends ZainCashException {}
