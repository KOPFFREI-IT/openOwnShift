<?php
/**
 * A business rule forbids the change in the current state (e.g. the last
 * active admin would disappear). Thrown by services with a message from the
 * language file; BaseController::checked() answers it with 409.
 */
final class RuleConflict extends DomainException {}
