<?php

namespace App\Support;

/** Shared GeoJSON Polygon validation and point-in-zone rules. */
final class DeliveryZoneGeometry
{
    public const MAX_VERTICES_PER_RING = 500;

    public const MAX_RINGS = 20;

    public const MAX_TOTAL_VERTICES = 1000;

    public static function isValidPolygonRings(mixed $rings): bool
    {
        if (! is_array($rings) || ! array_is_list($rings) || $rings === [] || count($rings) > self::MAX_RINGS) {
            return false;
        }

        $totalVertices = 0;
        foreach ($rings as $ring) {
            if (! self::isValidRing($ring)) {
                return false;
            }

            $totalVertices += count($ring) - 1;
            if ($totalVertices > self::MAX_TOTAL_VERTICES) {
                return false;
            }
        }

        return self::hasValidTopology($rings);
    }

    public static function containsPoint(float $longitude, float $latitude, mixed $rings): bool
    {
        if (! self::isValidPolygonRings($rings) || ! isset($rings[0]) || ! self::pointInRing($longitude, $latitude, $rings[0])) {
            return false;
        }

        foreach (array_slice($rings, 1) as $hole) {
            if (self::pointInRing($longitude, $latitude, $hole)) {
                return false;
            }
        }

        return true;
    }

    public static function isValidRing(mixed $ring): bool
    {
        if (! is_array($ring) || ! array_is_list($ring) || count($ring) < 4 || count($ring) > self::MAX_VERTICES_PER_RING + 1) {
            return false;
        }

        $positions = [];
        foreach ($ring as $coordinate) {
            if (! is_array($coordinate)
                || ! array_is_list($coordinate)
                || count($coordinate) < 2
                || ! is_numeric($coordinate[0] ?? null)
                || ! is_numeric($coordinate[1] ?? null)) {
                return false;
            }

            $longitude = (float) $coordinate[0];
            $latitude = (float) $coordinate[1];
            if (! is_finite($longitude) || ! is_finite($latitude) || abs($longitude) > 180 || abs($latitude) > 90) {
                return false;
            }

            $positions[] = [$longitude, $latitude];
        }

        $first = $positions[0];
        $last = $positions[array_key_last($positions)];
        if (abs($first[0] - $last[0]) > 1e-10 || abs($first[1] - $last[1]) > 1e-10) {
            return false;
        }

        $vertices = array_slice($positions, 0, -1);
        $uniqueVertices = array_unique(array_map(
            static fn (array $position): string => sprintf('%.10F,%.10F', $position[0], $position[1]),
            $vertices,
        ));
        if (count($uniqueVertices) < 3) {
            return false;
        }

        $edgeCount = count($vertices);
        $doubledArea = 0.0;
        for ($firstEdge = 0; $firstEdge < $edgeCount; $firstEdge++) {
            $start = $vertices[$firstEdge];
            $end = $vertices[($firstEdge + 1) % $edgeCount];
            if (abs($start[0] - $end[0]) <= 1e-10 && abs($start[1] - $end[1]) <= 1e-10) {
                return false;
            }
            $doubledArea += $start[0] * $end[1] - $end[0] * $start[1];
        }
        if (abs($doubledArea) <= 1e-12) {
            return false;
        }

        for ($firstEdge = 0; $firstEdge < $edgeCount; $firstEdge++) {
            for ($secondEdge = $firstEdge + 1; $secondEdge < $edgeCount; $secondEdge++) {
                if ($secondEdge === $firstEdge + 1 || ($firstEdge === 0 && $secondEdge === $edgeCount - 1)) {
                    continue;
                }
                if (self::segmentsIntersect(
                    $vertices[$firstEdge],
                    $vertices[($firstEdge + 1) % $edgeCount],
                    $vertices[$secondEdge],
                    $vertices[($secondEdge + 1) % $edgeCount],
                )) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<int, array<int, array{0: int|float|string, 1: int|float|string}>> $rings */
    public static function hasValidTopology(array $rings): bool
    {
        $outer = $rings[0] ?? null;
        if (! is_array($outer)) {
            return false;
        }

        for ($index = 1; $index < count($rings); $index++) {
            $hole = $rings[$index];
            if (! is_array($hole)
                || ! self::pointInRing((float) $hole[0][0], (float) $hole[0][1], $outer)
                || self::ringsIntersect($outer, $hole)) {
                return false;
            }

            for ($otherIndex = 1; $otherIndex < $index; $otherIndex++) {
                $otherHole = $rings[$otherIndex];
                if (self::ringsIntersect($otherHole, $hole)
                    || self::pointInRing((float) $hole[0][0], (float) $hole[0][1], $otherHole)
                    || self::pointInRing((float) $otherHole[0][0], (float) $otherHole[0][1], $hole)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<int, array{0: int|float|string, 1: int|float|string}> $firstRing @param array<int, array{0: int|float|string, 1: int|float|string}> $secondRing */
    private static function ringsIntersect(array $firstRing, array $secondRing): bool
    {
        for ($firstIndex = 0; $firstIndex < count($firstRing) - 1; $firstIndex++) {
            $firstStart = [(float) $firstRing[$firstIndex][0], (float) $firstRing[$firstIndex][1]];
            $firstEnd = [(float) $firstRing[$firstIndex + 1][0], (float) $firstRing[$firstIndex + 1][1]];
            for ($secondIndex = 0; $secondIndex < count($secondRing) - 1; $secondIndex++) {
                $secondStart = [(float) $secondRing[$secondIndex][0], (float) $secondRing[$secondIndex][1]];
                $secondEnd = [(float) $secondRing[$secondIndex + 1][0], (float) $secondRing[$secondIndex + 1][1]];

                if (max($firstStart[0], $firstEnd[0]) < min($secondStart[0], $secondEnd[0]) - 1e-10
                    || max($secondStart[0], $secondEnd[0]) < min($firstStart[0], $firstEnd[0]) - 1e-10
                    || max($firstStart[1], $firstEnd[1]) < min($secondStart[1], $secondEnd[1]) - 1e-10
                    || max($secondStart[1], $secondEnd[1]) < min($firstStart[1], $firstEnd[1]) - 1e-10) {
                    continue;
                }

                if (self::segmentsIntersect($firstStart, $firstEnd, $secondStart, $secondEnd)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<int, array{0: int|float|string, 1: int|float|string}> $ring */
    private static function pointInRing(float $longitude, float $latitude, array $ring): bool
    {
        $inside = false;
        for ($index = 0, $previous = count($ring) - 1; $index < count($ring); $previous = $index++) {
            $first = [(float) $ring[$index][0], (float) $ring[$index][1]];
            $second = [(float) $ring[$previous][0], (float) $ring[$previous][1]];
            $cross = ($longitude - $first[0]) * ($second[1] - $first[1])
                - ($latitude - $first[1]) * ($second[0] - $first[0]);
            if (abs($cross) < 1e-10
                && $longitude >= min($first[0], $second[0]) - 1e-10
                && $longitude <= max($first[0], $second[0]) + 1e-10
                && $latitude >= min($first[1], $second[1]) - 1e-10
                && $latitude <= max($first[1], $second[1]) + 1e-10) {
                return true;
            }
            $crossesLatitude = (($first[1] > $latitude) !== ($second[1] > $latitude))
                && ($longitude < (($second[0] - $first[0]) * ($latitude - $first[1])) / (($second[1] - $first[1]) ?: PHP_FLOAT_EPSILON) + $first[0]);
            if ($crossesLatitude) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** @param array{0: float, 1: float} $a @param array{0: float, 1: float} $b @param array{0: float, 1: float} $c @param array{0: float, 1: float} $d */
    private static function segmentsIntersect(array $a, array $b, array $c, array $d): bool
    {
        $abc = self::orientation($a, $b, $c);
        $abd = self::orientation($a, $b, $d);
        $cda = self::orientation($c, $d, $a);
        $cdb = self::orientation($c, $d, $b);
        if ((($abc > 1e-10 && $abd < -1e-10) || ($abc < -1e-10 && $abd > 1e-10))
            && (($cda > 1e-10 && $cdb < -1e-10) || ($cda < -1e-10 && $cdb > 1e-10))) {
            return true;
        }

        return (abs($abc) <= 1e-10 && self::pointOnSegment($a, $b, $c))
            || (abs($abd) <= 1e-10 && self::pointOnSegment($a, $b, $d))
            || (abs($cda) <= 1e-10 && self::pointOnSegment($c, $d, $a))
            || (abs($cdb) <= 1e-10 && self::pointOnSegment($c, $d, $b));
    }

    /** @param array{0: float, 1: float} $start @param array{0: float, 1: float} $end @param array{0: float, 1: float} $point */
    private static function orientation(array $start, array $end, array $point): float
    {
        return ($end[0] - $start[0]) * ($point[1] - $start[1])
            - ($end[1] - $start[1]) * ($point[0] - $start[0]);
    }

    /** @param array{0: float, 1: float} $start @param array{0: float, 1: float} $end @param array{0: float, 1: float} $point */
    private static function pointOnSegment(array $start, array $end, array $point): bool
    {
        return $point[0] >= min($start[0], $end[0]) - 1e-10
            && $point[0] <= max($start[0], $end[0]) + 1e-10
            && $point[1] >= min($start[1], $end[1]) - 1e-10
            && $point[1] <= max($start[1], $end[1]) + 1e-10;
    }
}
