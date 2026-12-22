package ztml

import (
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"
)

var datePattern = regexp.MustCompile(
	`^([0-9]{4})-([0-9]{2})-([0-9]{2})` +
		`(?:[Tt ]([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,9})?(?:[Zz]|([+-])([0-9]{2}):([0-9]{2}))?)?$`)

// dateTime is a date as written in the input. The offset is only ever printed:
// nothing is converted between time zones, so time is always in UTC.
type dateTime struct {
	time   time.Time
	offset string // such as +08:00
}

func parseDate(s string) (dateTime, bool) {
	match := datePattern.FindStringSubmatch(s)
	if match == nil {
		return dateTime{}, false
	}
	// A part that isn't in the input is "", which becomes 0.
	n := func(i int) int {
		value, _ := strconv.Atoi(match[i])
		return value
	}
	year, month, day, hour, minute, second := n(1), n(2), n(3), n(4), n(5), n(6)
	if hour > 23 || minute > 59 || second > 59 || n(8) > 23 || n(9) > 59 {
		return dateTime{}, false
	}
	t := time.Date(year, time.Month(month), day, hour, minute, second, 0, time.UTC)
	// time.Date turns February 30 into March 2. Such dates are invalid here.
	if t.Year() != year || int(t.Month()) != month || t.Day() != day {
		return dateTime{}, false
	}
	offset := "+00:00"
	if n(8) != 0 || n(9) != 0 {
		offset = match[7] + match[8] + ":" + match[9]
	}
	return dateTime{t, offset}, true
}

var dateDirectives = map[string]func(d dateTime) string{
	"%%":  func(d dateTime) string { return "%" },
	"%Y":  func(d dateTime) string { return fmt.Sprintf("%04d", d.time.Year()) },
	"%y":  func(d dateTime) string { return fmt.Sprintf("%02d", d.time.Year()%100) },
	"%m":  func(d dateTime) string { return fmt.Sprintf("%02d", d.time.Month()) },
	"%-m": func(d dateTime) string { return fmt.Sprintf("%d", d.time.Month()) },
	"%B":  func(d dateTime) string { return d.time.Month().String() },
	"%b":  func(d dateTime) string { return d.time.Month().String()[:3] },
	"%d":  func(d dateTime) string { return fmt.Sprintf("%02d", d.time.Day()) },
	"%-d": func(d dateTime) string { return fmt.Sprintf("%d", d.time.Day()) },
	"%e":  func(d dateTime) string { return fmt.Sprintf("%2d", d.time.Day()) },
	"%A":  func(d dateTime) string { return d.time.Weekday().String() },
	"%a":  func(d dateTime) string { return d.time.Weekday().String()[:3] },
	"%w":  func(d dateTime) string { return fmt.Sprintf("%d", d.time.Weekday()) },
	"%u":  func(d dateTime) string { return fmt.Sprintf("%d", (d.time.Weekday()+6)%7+1) },
	"%j":  func(d dateTime) string { return fmt.Sprintf("%03d", d.time.YearDay()) },
	"%H":  func(d dateTime) string { return fmt.Sprintf("%02d", d.time.Hour()) },
	"%-H": func(d dateTime) string { return fmt.Sprintf("%d", d.time.Hour()) },
	"%I":  func(d dateTime) string { return fmt.Sprintf("%02d", hour12(d)) },
	"%-I": func(d dateTime) string { return fmt.Sprintf("%d", hour12(d)) },
	"%M":  func(d dateTime) string { return fmt.Sprintf("%02d", d.time.Minute()) },
	"%S":  func(d dateTime) string { return fmt.Sprintf("%02d", d.time.Second()) },
	"%p":  func(d dateTime) string { return d.time.Format("PM") },
	"%P":  func(d dateTime) string { return d.time.Format("pm") },
	"%z":  func(d dateTime) string { return strings.Replace(d.offset, ":", "", 1) },
	"%:z": func(d dateTime) string { return d.offset },
	"%F":  func(d dateTime) string { return fmt.Sprintf("%04d", d.time.Year()) + d.time.Format("-01-02") },
	"%T":  func(d dateTime) string { return d.time.Format("15:04:05") },
	"%R":  func(d dateTime) string { return d.time.Format("15:04") },
}

func hour12(d dateTime) int { return (d.time.Hour()+11)%12 + 1 }

// directivePattern finds every %, with the rest of its directive if any.
var directivePattern = regexp.MustCompile(`(?s)%[-:]?.?`)

func (d dateTime) format(layout string) (string, error) {
	var unknown error
	result := directivePattern.ReplaceAllStringFunc(layout, func(directive string) string {
		write, ok := dateDirectives[directive]
		if !ok {
			unknown = valueError("unknown date format " + strconv.Quote(directive))
			return ""
		}
		return write(d)
	})
	return result, unknown
}
