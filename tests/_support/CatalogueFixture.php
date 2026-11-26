<?php

namespace Datacrest\Automation\Tests\Support;

use CodeIgniter\Database\BaseConnection;

/** Creates small stand-in `courses` / `faculties` tables in the TEST database (never a site database). */
final class CatalogueFixture
{
    public const AREAS = [10 => 'Monitoring and Evaluation Courses', 20 => 'Public Finance Courses', 30 => 'Aviation Courses'];

    public static function create(BaseConnection $db, string $prefix = ''): void
    {
        self::drop($db, $prefix);
        $db->query("CREATE TABLE {$prefix}faculties (facultyID INT PRIMARY KEY, facultyName VARCHAR(255))");
        $db->query("CREATE TABLE {$prefix}courses (courseID INT AUTO_INCREMENT PRIMARY KEY, facultyID INT, courseName VARCHAR(255), slug VARCHAR(250),
            duration FLOAT, status INT DEFAULT 1, dateModified TIMESTAMP NULL, introText LONGTEXT NULL)");
        foreach (self::AREAS as $id => $n) {
            $db->query("INSERT INTO {$prefix}faculties VALUES (?, ?)", [$id, $n]);
        }
        $titles = [
            10 => ['Monitoring and Evaluation Training Course', 'Data Analysis for Monitoring and Evaluation Training Course',
                   'Results Based Monitoring and Evaluation Training Course', 'Introduction to Impact Evaluation Training Course',
                   'Advanced Impact Evaluation Methods Training Course', 'GIS for Monitoring and Evaluation Training Course',
                   'Monitoring and Evaluation using Power BI 2015 Training Course'],
            20 => ['Public Finance Management Training Course', 'Programme Based Budgeting Training Course', 'Public Debt Management Training Course'],
            30 => ['Aviation Safety Management Systems Training Course'],
        ];
        foreach ($titles as $area => $list) {
            foreach ($list as $i => $t) {
                $db->query("INSERT INTO {$prefix}courses (facultyID, courseName, slug, duration, status, dateModified, introText) VALUES (?, ?, ?, ?, 1, '2026-11-01 10:00:00', ?)",
                    [$area, $t, strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $t), '-')), $i % 2 ? 10 : 5,
                     "<p>About {$t}.</p><p><strong>Module 1: Basics of {$t}</strong></p><ul><li>Key terms and definitions used</li><li>Practical exercise on tools</li></ul>"]);
            }
        }
    }

    public static function drop(BaseConnection $db, string $prefix = ''): void
    {
        $db->query("DROP TABLE IF EXISTS {$prefix}courses");
        $db->query("DROP TABLE IF EXISTS {$prefix}faculties");
    }
}
