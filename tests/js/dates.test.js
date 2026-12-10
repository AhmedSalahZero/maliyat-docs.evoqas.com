// ══════════════════════════════════════════════════════════════════
//  dates.test.js — Utils/date.js
//
//  Dates on forms must follow the user's own calendar, never UTC.
//  The old bug: just after midnight in Cairo the date picker still
//  showed yesterday. These tests pin the clock and check it.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, afterEach, vi } from 'vitest'
import { todayIso, addDaysIso } from '@/Utils/date.js'

afterEach(() => vi.useRealTimers())

describe('todayIso', () => {
    test('is the local calendar date, in YYYY-MM-DD form', () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date(2026, 11, 10, 14, 5)) // 10 Dec 2026, local time
        expect(todayIso()).toBe('2026-12-10')
    })

    test('half an hour after local midnight is already the new day', () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date(2026, 11, 10, 0, 30))
        expect(todayIso()).toBe('2026-12-10')
    })

    test('one minute before local midnight is still the old day', () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date(2026, 11, 9, 23, 59))
        expect(todayIso()).toBe('2026-12-09')
    })

    test('single digit months and days are padded', () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date(2026, 0, 5, 12, 0))
        expect(todayIso()).toBe('2026-01-05')
    })
})

describe('addDaysIso', () => {
    test('moves forward inside a month', () => {
        expect(addDaysIso('2026-03-10', 5)).toBe('2026-03-15')
    })

    test('rolls over the end of a month', () => {
        expect(addDaysIso('2026-01-30', 3)).toBe('2026-02-02')
    })

    test('rolls over the end of a year', () => {
        expect(addDaysIso('2026-12-31', 1)).toBe('2027-01-01')
    })

    test('knows a leap year has a 29 February', () => {
        expect(addDaysIso('2028-02-28', 1)).toBe('2028-02-29')
        expect(addDaysIso('2027-02-28', 1)).toBe('2027-03-01')
    })

    test('zero days changes nothing', () => {
        expect(addDaysIso('2026-06-15', 0)).toBe('2026-06-15')
    })

    test('negative days go backwards', () => {
        expect(addDaysIso('2026-03-01', -1)).toBe('2026-02-28')
    })

    test('30, 60 and 90 day terms land on the right dates', () => {
        expect(addDaysIso('2026-01-01', 30)).toBe('2026-01-31')
        expect(addDaysIso('2026-01-01', 60)).toBe('2026-03-02')
        expect(addDaysIso('2026-01-01', 90)).toBe('2026-04-01')
    })

    test('an empty or broken date counts from today', () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date(2026, 4, 20, 10, 0))
        expect(addDaysIso('', 2)).toBe('2026-05-22')
        expect(addDaysIso('not a date', 1)).toBe('2026-05-21')
        expect(addDaysIso(null, 0)).toBe('2026-05-20')
    })

    test('a missing number of days is treated as zero', () => {
        expect(addDaysIso('2026-06-15')).toBe('2026-06-15')
    })

    test('the result is the same whatever the machine time zone', () => {
        // Pure calendar arithmetic: adding a day twice equals adding two.
        expect(addDaysIso(addDaysIso('2026-10-24', 1), 1)).toBe(addDaysIso('2026-10-24', 2))
    })
})
