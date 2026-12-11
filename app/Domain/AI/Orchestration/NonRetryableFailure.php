<?php

namespace App\Domain\AI\Orchestration;

/**
 * Marks an exception whose failure must not be retried and whose message is safe to show the caller.
 *
 * AgentRunner turns every agent exception into a generic "failed" result; without this marker the orchestrator could not
 * tell "the provider hiccuped, try again" from "a person has to approve this first" or "the sandbox refused this". Only the
 * exceptions that implement it get the different treatment, so no existing agent's retry behaviour changes.
 */
interface NonRetryableFailure
{
}
