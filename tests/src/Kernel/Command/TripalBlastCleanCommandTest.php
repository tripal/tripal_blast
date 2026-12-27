<?php

namespace Drupal\Tests\tripal_blast\Kernel\Command;

use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\tripal_blast\Command\TripalBlastCleanCommand;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests the dr tripal-blast:clean command.
 *
 * @group TripalBlast
 */
#[Group('tripal-blast')]
#[RunTestsInSeparateProcesses]
class TripalBlastCleanCommandTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'tripal',
    'tripal_chado',
    'tripal_blast',
  ];

  /**
   * The command tester.
   *
   * @var \Symfony\Component\Console\Tester\CommandTester
   */
  protected CommandTester $commandTester;

  /**
   * The Drupal database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The Drupal file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected FileSystemInterface $fileSystem;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Initialize services.
    $this->database = $this->container->get('database');
    $this->fileSystem = $this->container->get('file_system');

    // Install the required database tables.
    $this->installSchema('tripal', ['tripal_jobs']);
    $this->installSchema('tripal_blast', ['blastjob']);

    // Create the directory used to store BLAST results.
    $tb_dir = 'public://tripal_blast';
    $success = $this->fileSystem->prepareDirectory(
      $tb_dir,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    );
    $this->assertTrue(
      $success,
      'Problem creating tripal_blast directory',
    );

    // Create the Symfony Console command.
    $command = new TripalBlastCleanCommand(
      $this->database,
      $this->fileSystem,
    );
    $this->commandTester = new CommandTester($command);

    // Set up the test job records.
    $now = time();
    $seven_days = 86400 * 7 + 1;

    $tripal_jobs = [
      [
        'job_id' => 1,
        'uid' => 1,
        'job_name' => 'job_finished',
        'modulename' => 'blast_job',
        'callback' => 'a:0:{}',
        'status' => 'Completed',
        'submit_date' => $now - $seven_days - 20,
        'start_time' => $now - $seven_days - 10,
        'end_time' => $now - $seven_days,
        'priority' => 0,
      ],
      [
        'job_id' => 2,
        'uid' => 2,
        'job_name' => 'job_running',
        'modulename' => 'blast_job',
        'callback' => 'a:0:{}',
        'status' => 'Running',
        'submit_date' => $now - 2000,
        'start_time' => $now - 1990,
        'priority' => 0,
      ],
      [
        'job_id' => 3,
        'uid' => 3,
        'job_name' => 'job_not_started',
        'modulename' => 'blast_job',
        'callback' => 'a:0:{}',
        'status' => 'Waiting',
        'submit_date' => $now - 1000,
        'priority' => 0,
      ],
    ];

    $blastjobs = [
      [
        'job_id' => 1,
        'uuid' => 'ed637ec7-24de-4b61-a3de-b4d4735e8a01',
        'blast_program' => 'blastn',
        'query_file' => '/tmp/tripalblastphpunittest_1.fna',
        'result_filestub' => 'public://tripal_blast/tripalblastphpunittest_1',
      ],
      [
        'job_id' => 2,
        'uuid' => 'ed637ec7-24de-4b61-a3de-b4d4735e8a02',
        'blast_program' => 'blastn',
        'query_file' => '/tmp/tripalblastphpunittest_2.fna',
        'result_filestub' => 'public://tripal_blast/tripalblastphpunittest_2',
      ],
      [
        'job_id' => 3,
        'uuid' => 'ed637ec7-24de-4b61-a3de-b4d4735e8a03',
        'blast_program' => 'blastn',
        'query_file' => '/tmp/tripalblastphpunittest_3.fna',
        'result_filestub' => 'public://tripal_blast/tripalblastphpunittest_3',
      ],
    ];

    // Insert Tripal job records.
    foreach ($tripal_jobs as $job) {
      $id = $this->database->insert('tripal_jobs')
        ->fields($job)
        ->execute();

      $this->assertEquals(
        $job['job_id'],
        $id,
        'Inserted tripal_jobs id mismatch',
      );
    }

    // Insert BLAST job records and create the corresponding files.
    foreach ($blastjobs as $job) {
      $this->database->insert('blastjob')
        ->fields($job)
        ->execute();

      // Create the query file for each job.
      $this->fileSystem->saveData(
        'x',
        $job['query_file'],
      );

      // Jobs 1 and 2 have completed output files.
      // Job 3 has not started, so it has no output files.
      if ($job['job_id'] < 3) {
        $extensions = [
          'xml',
          'asn',
          'tsv',
          'gff',
          'html',
        ];

        foreach ($extensions as $extension) {
          $this->fileSystem->saveData(
            'x',
            $job['result_filestub'] . '.' . $extension,
          );
        }
      }
    }
    if (isset($this->fileSystem)) {
      $files = $this->fileSystem->scanDirectory(
        '/tmp',
        '/tripalblastphpunittest/',
      );
      foreach ($files as $file) {
      }
    }

  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Note that these files will still be present only if a test failed.
    if (isset($this->fileSystem)) {
      $files = $this->fileSystem->scanDirectory(
        '/tmp',
        '/tripalblastphpunittest/',
      );
      foreach ($files as $file) {
        $this->fileSystem->delete($file->uri);
      }
    }

    parent::tearDown();
  }

  /**
   * Returns the number of records in a database table.
   *
   * @param string $table
   *   The table name.
   *
   * @return int
   *   Number of records.
   */
  protected function countRecords(string $table): int {
    return (int) $this->database->select($table)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Tests the "tripal-blast:clean" command.
   *
   * @return void
   *   No return value.
   */
  public function testCleanCommand(): void {

    // Test invalid age.
    $status = $this->commandTester->execute([
      '--age' => 'xyz',
    ]);

    $this->assertSame(Command::FAILURE, $status);
    $this->assertStringContainsString(
      'The --age argument specified is not a valid number',
      $this->commandTester->getDisplay(),
    );

    // Test negative age.
    $status = $this->commandTester->execute([
      '--age' => '-7',
    ]);

    $this->assertSame(Command::FAILURE, $status);
    $this->assertStringContainsString(
      'The --age argument must be a non-negative number',
      $this->commandTester->getDisplay(),
    );

    // Confirm validation did not change database records.
    $this->assertSame(3, $this->countRecords('tripal_jobs'));
    $this->assertSame(3, $this->countRecords('blastjob'));

    // Test with all jobs newer than the specified age.
    $status = $this->commandTester->execute([
      '--age' => '100',
    ]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'There are no blast jobs older than 100 days',
      $this->commandTester->getDisplay(),
    );

    // Test default parameters.
    $status = $this->commandTester->execute([]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'There are 1 blast jobs older than 7 days, having 6 output files',
      $this->commandTester->getDisplay(),
    );
    $this->assertStringContainsString(
      'No parameters provided, no files or jobs will be removed',
      $this->commandTester->getDisplay(),
    );

    $this->assertSame(3, $this->countRecords('tripal_jobs'));
    $this->assertSame(3, $this->countRecords('blastjob'));
    $this->assertFileExists('/tmp/tripalblastphpunittest_1.fna');

    // Delete old files only.
    $status = $this->commandTester->execute([
      '--files' => TRUE,
    ]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'There are 1 blast jobs older than 7 days, having 6 output files',
      $this->commandTester->getDisplay(),
    );

    $this->assertFileDoesNotExist('/tmp/tripalblastphpunittest_1.fna');
    $this->assertSame(3, $this->countRecords('tripal_jobs'));
    $this->assertSame(3, $this->countRecords('blastjob'));

    // Repeat deletion.
    $status = $this->commandTester->execute([
      '--files' => TRUE,
    ]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'There are 1 blast jobs older than 7 days, having 0 output files',
      $this->commandTester->getDisplay(),
    );

    // Delete blastjob entry.
    $status = $this->commandTester->execute([
      '--blastjob' => TRUE,
    ]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'Removing 1 blastjob table entries',
      $this->commandTester->getDisplay(),
    );

    $this->assertSame(2, $this->countRecords('blastjob'));
    $this->assertSame(3, $this->countRecords('tripal_jobs'));

    // Delete tripal_jobs entry.
    $status = $this->commandTester->execute([
      '--tripaljob' => TRUE,
    ]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'Removing 1 tripal_jobs table entries',
      $this->commandTester->getDisplay(),
    );

    $this->assertSame(2, $this->countRecords('tripal_jobs'));
    $this->assertSame(2, $this->countRecords('blastjob'));

    // Confirm there are no remaining old jobs.
    $status = $this->commandTester->execute([
      '--tripaljob' => TRUE,
    ]);

    $this->assertSame(Command::SUCCESS, $status);
    $this->assertStringContainsString(
      'There are no blast jobs older than 7 days',
      $this->commandTester->getDisplay(),
    );

    // Delete remaining jobs in verbose mode.
    $status = $this->commandTester->execute(
      [
        '--age' => '0.01',
        '--tripaljob' => TRUE,
      ],
      [
        'verbosity' => OutputInterface::VERBOSITY_VERBOSE,
      ],
    );

    $this->assertSame(Command::SUCCESS, $status);

    $messages = $this->commandTester->getDisplay();

    $expectations = [
      'There are 2 blast jobs older than 0.01 days, having 7 output files',
      'Removing file "/tmp/tripalblastphpunittest_2.fna"',
      'Removing file "public://tripal_blast/tripalblastphpunittest_2.xml"',
      'Removing file "public://tripal_blast/tripalblastphpunittest_2.asn"',
      'Removing file "public://tripal_blast/tripalblastphpunittest_2.tsv"',
      'Removing file "public://tripal_blast/tripalblastphpunittest_2.gff"',
      'Removing file "public://tripal_blast/tripalblastphpunittest_2.html"',
      'Removing file "/tmp/tripalblastphpunittest_3.fna"',
      'Removing directory "public://tripal_blast"',
      'Removing 2 blastjob table entries',
      'Removing 2 tripal_jobs table entries',
    ];

    foreach ($expectations as $expectation) {
      $this->assertStringContainsString(
        $expectation,
        $messages,
        'Did not receive expected command output.',
      );
    }

    // Confirm all records were deleted.
    $this->assertSame(0, $this->countRecords('blastjob'));
    $this->assertSame(0, $this->countRecords('tripal_jobs'));

    // Confirm all query files were deleted.
    $this->assertFileDoesNotExist('/tmp/tripalblastphpunittest_2.fna');
    $this->assertFileDoesNotExist('/tmp/tripalblastphpunittest_3.fna');
  }

}
