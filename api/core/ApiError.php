<?php
/**
 * Ends an action with an error response. Thrown by BaseController::fail()
 * and caught by the router.
 *
 * Derived from \Error on purpose: controllers catch \Exception to turn
 * unexpected failures into a generic message, and an intended error response
 * must pass through those blocks unchanged. BaseController::transaction()
 * catches \Throwable, rolls back and rethrows, so nothing is half saved.
 */
final class ApiError extends \Error {
    public function __construct(public readonly ApiResponse $response) {
        parent::__construct('HTTP ' . $response->status);
    }
}
