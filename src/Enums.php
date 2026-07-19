<?php

declare(strict_types=1);

/**
 * How a listing may be sorted.
 *
 * Replaces the legacy `$sortableFields = ['name','size','modified']` array
 * and the hand-checked strings scattered through the old sort logic.
 */
enum SortField: string
{
    case Name = 'name';
    case Size = 'size';
    case Modified = 'modified';

    /**
     * Safely parse a request value into a SortField, defaulting to Name for
     * anything missing or unrecognised. Never throws on hostile input.
     */
    public static function fromRequest(?string $v): self
    {
        return self::tryFrom($v ?? '') ?? self::Name;
    }
}

/**
 * The direction a listing is sorted in.
 *
 * Replaces the legacy `asc`/`desc` string checks.
 */
enum SortOrder: string
{
    case Asc = 'asc';
    case Desc = 'desc';

    /**
     * Flip the order (used to build the "click to reverse sort" links).
     */
    public function toggle(): self
    {
        return match ($this) {
            self::Asc => self::Desc,
            self::Desc => self::Asc,
        };
    }

    /**
     * Safely parse a request value into a SortOrder, defaulting to Asc.
     */
    public static function fromRequest(?string $v): self
    {
        return self::tryFrom($v ?? '') ?? self::Asc;
    }
}

/**
 * Outcome of processing a single uploaded file.
 *
 * Replaces the legacy int-return-code pattern (`__processUpload(): int`
 * returning false/true/2/3) with a self-documenting, exhaustively
 * matchable set of cases.
 */
enum UploadResult
{
    case Ok;
    case Exists;
    case BlockedType;
    case TooLarge;
    case Empty;
    case Disabled;
    case Failed;

    /**
     * A human-readable message describing this outcome, suitable for a
     * flash message. Never includes attacker-controlled data (kept generic
     * on purpose — see docs/plans/02-security.md V14, path-oracle note).
     */
    public function message(): string
    {
        return match ($this) {
            self::Ok => 'File uploaded successfully.',
            self::Exists => 'A file with that name already exists.',
            self::BlockedType => 'That file type is not allowed.',
            self::TooLarge => 'The file is too large to upload.',
            self::Empty => 'The uploaded file was empty.',
            self::Disabled => 'Uploads are currently disabled.',
            self::Failed => 'The upload failed. Please try again.',
        };
    }

    /**
     * True only for the successful outcome.
     */
    public function isSuccess(): bool
    {
        return $this === self::Ok;
    }
}
