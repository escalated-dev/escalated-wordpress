<?php

namespace Escalated\Support;

/**
 * An enrolment could not be read or written, which says nothing about whether
 * the user has one or whether their code is valid.
 */
class TwoFactorUnavailable extends \RuntimeException {}
