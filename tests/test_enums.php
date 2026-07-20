<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Enums.php';

test('SortField::fromRequest defaults to Name for null', function (): void {
    assert_eq(SortField::Name, SortField::fromRequest(null));
});

test('SortField::fromRequest defaults to Name for garbage input', function (): void {
    assert_eq(SortField::Name, SortField::fromRequest('not-a-field'));
    assert_eq(SortField::Name, SortField::fromRequest(''));
    assert_eq(SortField::Name, SortField::fromRequest('../../etc/passwd'));
});

test('SortField::fromRequest parses valid values', function (): void {
    assert_eq(SortField::Name, SortField::fromRequest('name'));
    assert_eq(SortField::Size, SortField::fromRequest('size'));
    assert_eq(SortField::Modified, SortField::fromRequest('modified'));
});

test('SortOrder::fromRequest defaults to Asc', function (): void {
    assert_eq(SortOrder::Asc, SortOrder::fromRequest(null));
    assert_eq(SortOrder::Asc, SortOrder::fromRequest('sideways'));
});

test('SortOrder::fromRequest parses valid values', function (): void {
    assert_eq(SortOrder::Asc, SortOrder::fromRequest('asc'));
    assert_eq(SortOrder::Desc, SortOrder::fromRequest('desc'));
});

test('SortOrder::toggle flips direction both ways', function (): void {
    assert_eq(SortOrder::Desc, SortOrder::Asc->toggle());
    assert_eq(SortOrder::Asc, SortOrder::Desc->toggle());
});

test('UploadResult::message is non-empty for every case', function (): void {
    foreach (UploadResult::cases() as $case) {
        assert_true($case->message() !== '', "message for {$case->name} must not be empty");
    }
});

test('UploadResult::isSuccess is true only for Ok', function (): void {
    foreach (UploadResult::cases() as $case) {
        $expected = $case === UploadResult::Ok;
        assert_eq($expected, $case->isSuccess(), "isSuccess mismatch for {$case->name}");
    }
});
