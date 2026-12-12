<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Exceptions;

use RuntimeException;

/**
 * Someone else holds the editor lock on the record an agent tried to change.
 *
 * MCP v1 reports it with the frozen `conflict` code and its own message, so clients
 * keep one retry path while the person reading the reply learns why it failed.
 */
final class AgentBridgeMcpV1ContentLockedException extends RuntimeException {}
