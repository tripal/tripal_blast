<?php

namespace Drupal\Tests\tripal_blast\Kernel;

use Drupal\tripal_blast\Services\TripalBlastDatabaseService;
use Drupal\Tests\tripal_blast\Traits\TripalBlastTestTrait;
use Drupal\Tests\tripal_chado\Kernel\ChadoTestKernelBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal_blast\Services\TripalBlastJobService;
use Drupal\tripal_chado\Database\ChadoConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Tripal BLAST job service.
 */
#[Group('tripal-blast')]
#[RunTestsInSeparateProcesses]
class TripalBlastJobServiceTest extends ChadoTestKernelBase {

  use TripalBlastTestTrait;
  use UserCreationTrait;

  /**
   * The path to tripal_blast module.
   *
   * @var string
   */
  private string $module_path;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'tripal', 'tripal_chado', 'tripal_blast'];

  /**
   * The YAML file indicating the scenarios to test.
   *
   * @var string
   */
  protected string $yaml_info_file = __DIR__ . '/tripalBlastJobs.yml';

  /**
   * Describes the environment to setup for this test.
   *
   * @var array
   *   An array with the following keys:
   *   - chado_version: the version of chado to test under.
   */
  protected array $system_under_test;

  /**
   * Describes the scenarios to test.
   *
   * This will be used in combination with the data provider. It can't be
   * accessed directly in the dataProvider due to the way that PHPUnit is
   * setup.
   *
   * @var array
   *  A list of scenarios where each one has the following keys:
   *  - label: A human-readable label for the scenario to be used in assert
   *    messages.
   *  - description: A description of the scenario and what you are wanting to
   *    test. This will not be used in the test but is rather there to help
   *    people reading the YAML file and to make it easier to maintain.
   *  - tripal_cv_obo: The values to insert into this table that define
   *    the name of the ontology and location of the obo file.
   *  - expect: An array of table.column expected values to confirm that
   *    they have been imported.
   */
  protected array $scenarios;

  /**
   * The list of blast databases used for testing.
   *
   * @var TripalBlastDatabase[]
   *   An associative array where the key is the database id and value is the
   *   TripalBlastDatabase entity.
   */
  protected array $blast_databases = [];

  /**
   * A Database query interface for querying Chado using Tripal DBX.
   *
   * @var \Drupal\tripal_chado\Database\ChadoConnection
   */
  protected ChadoConnection $chado_connection;

  /**
   * The directory containing test fixtures.
   *
   * @var string
   */
  protected string $fixture_dir;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    \Drupal::state()->set('is_a_test_environment', TRUE);
    $this->prepareEnvironment(['TripalImporter']);
    $this->installSchema('tripal_blast', ['blastjob']);

    // Get the info from the YAML file.
    // First retrieve info from the YAML file for this particular test.
    [$this->system_under_test, $this->scenarios] = $this->getTestInfoFromYaml($this->yaml_info_file);

    // Create the blast databases used for testing.
    foreach ($this->system_under_test['databases'] as $blastdb) {
      $database = $this->createBlastDatabase($blastdb);
      $this->blast_databases[$database->id()] = $database;
    }

    $user = $this->createUser(['access content']);
    $this->setCurrentUser($user);

    $this->module_path = $this->container->get('module_handler')
      ->getModule('tripal_blast')
      ->getPath();

    // We need to mock the logger to test the progress reporting.
    $mock_logger = $this->getMockBuilder(TripalLogger::class)
      ->onlyMethods(['error', 'warning'])
      ->getMock();

    $mock_logger->method('error')
      ->willReturnCallback(function ($message, $context, $options) {
        print str_replace(array_keys($context), $context, $message);
        return NULL;
      });
    $mock_logger->method('warning')
      ->willReturnCallback(function ($message, $context, $options) {
        print str_replace(array_keys($context), $context, $message);
        return NULL;
      });
    $this->container->set('tripal.logger', $mock_logger);

    // Create a test chado instance as needed by our service.
    $this->chado_connection = $this->createTestSchema(ChadoTestKernelBase::INIT_CHADO_EMPTY);
    $this->container->set('tripal_chado.database', $this->chado_connection);

    $this->fixture_dir = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6';
  }

  /**
   * Returns a blast job service object.
   *
   * Because some tests create mock services that are dependencies of this
   * service, we can't do this in setUp(), we have to create the mock
   * services first.
   *
   * @return Drupal\tripal_blast\Services\TripalBlastJobService
   *   The blast job service object.
   */
  protected function getBlastJobService(): TripalBlastJobService {
    // Create the job service.
    $blast_job_service = $this->container->get('tripal_blast.job_service');

    // Validate it.
    $this->assertInstanceOf(TripalBlastJobService::class, $blast_job_service);

    // Initialize a uuid so we do not need to call createJobDirectory().
    $blast_job_service->setUuid();

    return $blast_job_service;
  }

  /**
   * Prepares the output files for a blast job.
   *
   * @return array
   *   An associative array of output file paths with the following keys:
   *   - archive
   *   - xml
   *   - tsv
   *   - html
   *   - gff
   */
  public function prepareOutputFile(): array {
    // Prepare temp directory storage.
    $temp_dir = sys_get_temp_dir() . '/tripal_blast_runjob_' . uniqid();
    mkdir($temp_dir, 0755, TRUE);
    $output_filestub = $temp_dir . '/tripal_blast_test_job';

    // Construct output files.
    $output_file = [];

    $file_types = [
      'archive' => 'asn',
      'xml' => 'xml',
      'tsv' => 'tsv',
      'html' => 'html',
      'gff' => 'gff',
    ];
    foreach ($file_types as $type => $extension) {
      $output_file[$type] = $output_filestub . '.' . $extension;
    }

    return $output_file;
  }

  /**
   * Get the list of scenarios to test.
   *
   * @return array
   *   The test scenarios.
   */
  public static function provideScenarios(): array {
    $scenarios = [];

    $scenarios[] = [
      0,
      'Simple blastn job',
    ];

    return $scenarios;
  }

  /**
   * Tests that a blastjob record is saved and returned by the service.
   *
   * @dataProvider provideScenarios
   */
  #[DataProvider('provideScenarios')]
  public function testJobsSaveAndJobsGetJobByJobId(int $current_scenario_key, string $current_scenario_label): void {
    $current_scenario = $this->scenarios[$current_scenario_key];
    $this->assertEquals($current_scenario_label, $current_scenario['label'], "The scenario label does not match the expected label.");

    $blast_job_service = $this->getBlastJobService();
    $job_parameters = $blast_job_service->createBlastJob($current_scenario['job']);
    $this->assertIsNumeric($job_parameters['job_id'], "The job_id returned from createBlastJob is not numeric.");
    $this->assertEquals(strlen($job_parameters['uuid']), 36, "The uuid returned from createBlastJob is not 36 characters long.");

    $job = $blast_job_service->jobsGetJobByJobId($job_parameters['job_id'], ['skip_file_check' => TRUE]);
    $this->assertIsObject($job);
    // @todo implement a way to compare the job object with the expected values.
    // $this->assertBlastJobContains($current_scenario['expectations']['job'],
    // $job, "The retrieved job does not match what we expected.");.
  }

  /**
   * Tests that a user-uploaded database returns the expected job metadata.
   */
  public function testUploadedBlastdbForNucleotideTarget(): void {
    $query_file = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6/Chlamydomonas_gene.fasta';
    $target_file = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6/Chlamydomonas_reinhardtii_v5.6.nsq';

    $blast_job_service = $this->getBlastJobService();
    $job_parameters = $blast_job_service->createBlastJob([
      'blast_program' => 'blastn',
      'target_file' => $target_file,
      'query_file' => $query_file,
      'options' => ['eVal' => '1e-10'],
    ]);

    $this->assertIsNumeric($job_parameters['job_id'], "The job_id returned from createBlastJob is not numeric.");
    $this->assertEquals(strlen($job_parameters['uuid']), 36, "The uuid returned from createBlastJob is not 36 characters long.");

    $job = $blast_job_service->jobsGetJobByJobId($job_parameters['job_id'], ['skip_file_check' => TRUE]);
    $this->assertIsObject($job, "Did not return a valid job Id.");
    $this->assertSame('User Uploaded', $job->blastdb->db_name, "The User Uploaded DB is not set correctly.");
    $this->assertSame($target_file, $job->blastdb->db_path, "The User Uploaded DB path is not set correctly.");
    $this->assertTrue($job->blastdb->linkout->none, "The linkout type is not set correctly.");
    $this->assertSame('nucleotide', $job->blastdb->db_dbtype, "The database type is not set correctly.");
  }

  /**
   * Tests that a user-uploaded protein database returns protein db_dbtype.
   */
  public function testUploadedBlastdbForProteinTarget(): void {
    $query_file = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6/Chlamydomonas_gene.fasta';
    $target_file = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6/Chlamydomonas_reinhardtii_v5.6_protein.nsq';

    $blast_job_service = $this->getBlastJobService();
    $job_parameters = $blast_job_service->createBlastJob([
      'blast_program' => 'blastp',
      'target_file' => $target_file,
      'query_file' => $query_file,
      'options' => ['eVal' => '1e-10'],
    ]);

    $this->assertIsNumeric($job_parameters['job_id'], "The job_id returned from createBlastJob is not numeric.");
    $this->assertEquals(strlen($job_parameters['uuid']), 36, "The uuid returned from createBlastJob is not 36 characters long.");

    $job = $blast_job_service->jobsGetJobByJobId($job_parameters['job_id'], ['skip_file_check' => TRUE]);
    $this->assertIsObject($job, "Did not return a valid job Id.");
    $this->assertSame('User Uploaded', $job->blastdb->db_name, "The User Uploaded DB is not set correctly.");
    $this->assertSame($target_file, $job->blastdb->db_path, "The User Uploaded DB path is not set correctly.");
    $this->assertTrue($job->blastdb->linkout->none, "The linkout type is not set correctly.");
    $this->assertSame('protein', $job->blastdb->db_dbtype, "The database type is not set correctly.");
  }

  /**
   * Tests encoding and decoding a blast job id secret.
   *
   * @dataProvider provideScenarios
   */
  #[DataProvider('provideScenarios')]
  public function testJobsBlastMakeSecretAndRevealSecret(int $current_scenario_key, string $current_scenario_label): void {
    $current_scenario = $this->scenarios[$current_scenario_key];
    $this->assertEquals($current_scenario_label, $current_scenario['label'], "The scenario label does not match the expected label.");

    $blast_job_service = $this->getBlastJobService();
    $job_parameters = $blast_job_service->createBlastJob($current_scenario['job']);
    $this->assertIsNumeric($job_parameters['job_id'], "The job_id returned from createBlastJob is not numeric.");
    $this->assertEquals(strlen($job_parameters['uuid']), 36, "The uuid returned from createBlastJob is not 36 characters long.");

    $revealed = (string) $blast_job_service->jobsBlastRevealSecret($job_parameters['uuid']);
    $this->assertSame((string) $job_parameters['job_id'], $revealed);
  }

  /**
   * Provides data for testJobsBlastRevealSecretInvalid() method.
   *
   * @return array
   *   Data to use for the test.
   */
  public static function provideDataForTestJobsBlastRevealSecretInvalid(): array {
    return [
      "Expired blast secret" => [
        'secret' => '1234b567-c85e-12f5-c325-718327814391',
        'expected_error' => '',
        'expected_return' => FALSE,
      ],
    ];
  }

  /**
   * Tests jobsBlastRevealSecret() with invalid secret.
   *
   * @param mixed $secret
   *   A string or an integer containing the secret.
   * @param string $expected_error
   *   A string containing the expected error.
   * @param string|bool $expected_return
   *   If FALSE, we expect no output messages.
   *   If a string, contains text that we expect in the output messages.
   *
   * @dataProvider provideDataForTestJobsBlastRevealSecretInvalid
   */
  #[DataProvider('provideDataForTestJobsBlastRevealSecretInvalid')]
  public function testJobsBlastRevealSecretInvalid(mixed $secret, string $expected_error, string|bool $expected_return): void {
    $blast_job_service = $this->getBlastJobService();
    ob_start();
    $revealed = $blast_job_service->jobsBlastRevealSecret($secret);
    $printed_output = ob_get_contents();
    ob_end_clean();

    $this->assertEquals($expected_return, $revealed, "The expected return value was not received for secret \"$secret\"");
    if ($expected_error) {
      $this->assertStringContainsString($expected_error, $printed_output, 'The expected logger error did not occur when invalid secret is provided.');
    }
    else {
      $this->assertEmpty($expected_error, $printed_output, "We did not expect a logger error for secret \"$secret\".");
    }
  }

  /**
   * Tests that recent blast jobs are rendered into a form table.
   *
   * @dataProvider provideScenarios
   */
  #[DataProvider('provideScenarios')]
  public function testJobsCreateTableReturnsExpectedRows(int $current_scenario_key, string $current_scenario_label): void {
    $current_scenario = $this->scenarios[$current_scenario_key];
    $this->assertEquals($current_scenario_label, $current_scenario['label'], "The scenario label does not match the expected label.");

    // Let's get the recent jobs and confirm that there are none.
    $blast_job_service = $this->getBlastJobService();
    $recent_jobs = $blast_job_service->jobsGetRecentJobs([$current_scenario['job']['blast_program']]);
    $this->assertIsArray($recent_jobs, "jobsGetRecentJobs should always return an array.");
    $this->assertCount(0, $recent_jobs, "The recent jobs array is not empty when it should be.");
    // Also check the count.
    $recent_jobs_count = $blast_job_service->jobsCountRecentJobs();
    $this->assertSame(0, $recent_jobs_count, "The recent jobs count is not zero when it should be.");

    // Now we create the job.
    $job_parameters = $blast_job_service->createBlastJob($current_scenario['job']);
    $this->assertIsNumeric($job_parameters['job_id'], "The job_id returned from createBlastJob is not numeric.");
    $this->assertEquals(strlen($job_parameters['uuid']), 36, "The uuid returned from createBlastJob is not 36 characters long.");

    // Test that we can create the display table for the recent jobs.
    // We need to set the session variable that the service uses to determine
    // which jobs to display.
    $secret = $job_parameters['uuid'];
    $previous_session = $_SESSION['blast_jobs'] ?? NULL;
    $_SESSION['blast_jobs'] = [$secret];

    // Lets retrieve the recent jobs and confirm that the job we just created
    // is in the list.
    $recent_jobs = $blast_job_service->jobsGetRecentJobs([$current_scenario['job']['blast_program']]);
    $this->assertIsArray($recent_jobs, "The recent jobs returned from jobsGetRecentJobs is not an array.");
    $this->assertCount(1, $recent_jobs, "The recent jobs array does not contain the expected number of jobs.");
    $this->assertArrayHasKey($job_parameters['job_id'], $recent_jobs, "The recent jobs array does not contain the job_id of the job we just created.");
    // Also check the count.
    $recent_jobs_count = $blast_job_service->jobsCountRecentJobs();
    $this->assertSame(1, $recent_jobs_count, "The recent jobs count is not one when it should be.");

    try {
      $jobs_table = $blast_job_service->jobsCreateTable([$current_scenario['job']['blast_program']]);
      $this->assertSame('Recent Jobs', $jobs_table['#title']);
      $this->assertCount(1, $jobs_table['#rows']);

      $expectations = $current_scenario['expectations'];
      $row = $jobs_table['#rows'][0];
      $this->assertStringContainsString($expectations['query']['name'], (string) $row[0]);
      $this->assertSame($expectations['job']['blastdb']['db_name'], $row[1]);
      $this->assertStringContainsString('See Results', (string) $row[3]);
    }
    finally {
      if ($previous_session === NULL) {
        unset($_SESSION['blast_jobs']);
      }
      else {
        $_SESSION['blast_jobs'] = $previous_session;
      }
    }
  }

  /**
   * Tests jobsGetRecentJobs() methods.
   *
   * This tests the cases when the type of the recent job was not in the array.
   */
  public function testGetRecentJobsIncorrectProgram() {
    $job_parameters = [
      'blast_program' => 'blastn',
      'target_blastdb' => 123450,
      'target_file' => $this->fixture_dir . '/Chlamydomonas_reinhardtii_v5.6.nsq',
      'query_file' => $this->fixture_dir . '/Chlamydomonas_gene.fasta',
      'result_filestub' => $this->fixture_dir . '/Chlamydomonas_reinhardtii_v5.6',
    ];

    $blast_job_service = $this->getBlastJobService();
    $job_parameters = $blast_job_service->createBlastJob($job_parameters);

    $secret = $job_parameters['uuid'];
    $_SESSION['blast_jobs'] = [$secret];

    $recent_jobs = $blast_job_service->jobsGetRecentJobs(['blastp']);

    $this->assertIsArray($recent_jobs, "The recent jobs returned from jobsGetRecentJobs is not an array.");
    $this->assertCount(0, $recent_jobs, "The recent jobs array does not contain the expected number of jobs.");
    $this->assertTrue(!in_array($job_parameters['job_id'], $recent_jobs), "The recent jobs array does not contain the job_id of the job we just created.");
  }

  /**
   * Tests the successful cases of runJob() method.
   */
  public function testValidRunJob(): void {
    $query_file = $this->fixture_dir . '/Chlamydomonas_gene.fasta';
    $database_prefix = $this->fixture_dir . '/Chlamydomonas_reinhardtii_v5.6';

    $temp_dir = sys_get_temp_dir() . '/tripal_blast_runjob_' . uniqid();
    mkdir($temp_dir, 0755, TRUE);

    $config = \Drupal::configFactory()->getEditable('tripal_blast.settings');
    $config->set('tripal_blast_config_general.path', '/usr/local/bin/')
      ->set('tripal_blast_config_general.threads', 1)
      ->save();

    $output_stub = $temp_dir . '/tripal_blast_test_job';
    $blast_job_service = $this->getBlastJobService();
    ob_start();
    $result = $blast_job_service::runJob('blastn', $query_file, $database_prefix, $output_stub, ['evalue' => '1e-5']);
    ob_end_clean();

    $this->assertTrue($result, 'runJob should complete successfully and return TRUE.');
    $this->assertFileExists($output_stub . '.asn', 'Blast Job is expected to return a .asn file.');
    $this->assertFileExists($output_stub . '.xml', 'Blast Job is expected to return a .xml file.');
    $this->assertFileExists($output_stub . '.tsv', 'Blast Job is expected to return a .tsv file.');
    $this->assertFileExists($output_stub . '.gff', 'Blast Job is expected to return a .gff file.');
    $this->assertFileExists($output_stub . '.html', 'Blast Job is expected to return a .html file.');
  }

  /**
   * Tests the runJob() error messages when different file formats are missing.
   */
  public function testRunJobHandlesMissingFormatterOutputs(): void {
    $query_file = $this->fixture_dir . '/Chlamydomonas_gene.fasta';
    $database_prefix = $this->fixture_dir . '/Chlamydomonas_reinhardtii_v5.6';

    $temp_dir = sys_get_temp_dir() . '/tripal_blast_runjob_missing_' . uniqid();
    mkdir($temp_dir, 0755, TRUE);

    $output_stub = $temp_dir . '/tripal_blast_test_job';
    touch($output_stub . '.asn');

    $mock_job_service = $this->getMockBuilder(TripalBlastJobService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getBlastCommand', 'jobsConvertTSVtoGFF3', 'setUuid'])
      ->getMock();
    $mock_job_service->method('getBlastCommand')
      ->willReturn(['/bin/true', '/bin/true']);
    $mock_job_service->expects($this->once())
      ->method('jobsConvertTSVtoGFF3');
    $mock_job_service->method('setUuid');

    $this->container->set('tripal_blast.job_service', $mock_job_service);

    $options = serialize([
      'gapopen' => '5_2',
      'evalue' => '1e-5',
    ]);

    $blast_job_service = $this->getBlastJobService();
    ob_start();
    $result = $blast_job_service::runJob('blastn', $query_file, $database_prefix, $output_stub, $options);
    $printed_output = ob_get_contents();
    ob_end_clean();

    $this->assertTrue($result, 'runJob should complete and return TRUE when formatter outputs are missing.');
    $this->assertFileExists($output_stub . '.asn', 'We expected an .asn file to be present, but it is missing.');
    $this->assertStringContainsString('Unable to convert BLAST ASN.1 archive to XML', $printed_output, 'The expected logger error did not occur when generating the XML file.');
    $this->assertStringContainsString('Unable to convert BLAST ASN.1 archive to Tabular Output', $printed_output, 'The expected logger error did not occur when generating the tabular file.');
    $this->assertStringContainsString('Unable to convert BLAST Tabular Output to GFF Output', $printed_output, 'The expected logger error did not occur when generating the GFF file.');
    $this->assertStringContainsString('Unable to convert BLAST ASN.1 archive to HTML Output', $printed_output, 'The expected logger error did not occur when generating the HTML file.');
  }

  /**
   * Tests runJob() method's missing archive error message.
   */
  public function testRunJobHandlesMissingArchiveOutput(): void {
    $query_file = $this->fixture_dir . '/Chlamydomonas_gene.fasta';
    $database_prefix = $this->fixture_dir . '/Chlamydomonas_reinhardtii_v5.6';

    $temp_dir = sys_get_temp_dir() . '/tripal_blast_runjob_noarchive_' . uniqid();
    mkdir($temp_dir, 0755, TRUE);

    $output_stub = $temp_dir . '/tripal_blast_test_job';

    $mock_job_service = $this->getMockBuilder(TripalBlastJobService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getBlastCommand', 'jobsConvertTSVtoGFF3', 'setUuid'])
      ->getMock();
    $mock_job_service->method('getBlastCommand')
      ->willReturn(['/bin/true', '/bin/true']);
    $mock_job_service->expects($this->never())
      ->method('jobsConvertTSVtoGFF3');
    $mock_job_service->method('setUuid');

    $this->container->set('tripal_blast.job_service', $mock_job_service);

    $blast_job_service = $this->getBlastJobService();
    ob_start();
    $result = $blast_job_service::runJob('blastn', $query_file, $database_prefix, $output_stub, ['evalue' => '1e-5']);
    $printed_output = ob_get_contents();
    ob_end_clean();

    $this->assertFalse($result, 'runJob should return FALSE when the BLAST archive file is not produced.');
    $this->assertFalse(file_exists($output_stub . '.asn'), 'The archive file should not exist.');
    $this->assertStringContainsString('BLAST did not complete successfully as is implied by the lack of output file', $printed_output, 'The expected error message for missing archive was not logged.');
  }

  /**
   * Tests the logger error in rubJob related to BLAST command generation.
   */
  public function testRunJobErrors() {
    $query_file = $this->fixture_dir . '/Chlamydomonas_gene.fasta';

    $temp_dir = sys_get_temp_dir() . '/tripal_blast_runjob_' . uniqid();
    mkdir($temp_dir, 0755, TRUE);

    $config = \Drupal::configFactory()->getEditable('tripal_blast.settings');
    $config->set('tripal_blast_config_general.path', '/usr/local/bin/')
      ->set('tripal_blast_config_general.threads', 1)
      ->save();

    $output_stub = $temp_dir . '/tripal_blast_test_job';

    $blast_job_service = $this->getBlastJobService();
    ob_start();
    $blast_job_service::runJob('blastn', $query_file, 'tmp/usr/blastn', $output_stub, ['evalue' => '1e-5']);
    $printed_output = ob_get_contents();
    ob_end_clean();

    $this->assertStringContainsString(
      "Unable to generate the BLAST command for execution. The error was:",
      $printed_output,
      "The exception thrown does not have the message we expected when calling runJob() method."
    );
  }

  /**
   * Provides data for testCreateBlastJobErrors() method.
   *
   * @return array
   *   Each scenario contains an array containing the following sub arrays:
   *   - An array containing the inputs with the following keys:
   *     - blast_program: The BLAST program to execute (i.e.: blastn, tblastn,
   *       tblastx, blastp, blastx).
   *     - target_blastdb: The tripal_blast_database id of the target database
   *       to search against.
   *     - target_file: The full path to the file containing the target
   *       database.
   *     - query_file: The full path to the file containing the query sequence.
   *     - result_filestub: The full path to the file where the results will
   *       be written (without file type suffix).
   *   - An array containing the expected exception messages thrown for each
   *     case:
   *     - 'expected_exception': Expected exception message.
   */
  public static function provideDataForTestCreateBlastJobErrors() {
    return [
      'missing program' => [
        [
          'target_blastdb' => 123450,
          'target_file' => 'Chlamydomonas_reinhardtii_v5.6.nsq',
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        [
          'expected_exception' => "Missing required parameter 'blast_program' when creating a new BLAST job.",
        ],
      ],
      'invalid program' => [
        [
          'blast_program' => 'tpblastn',
          'target_blastdb' => 123450,
          'target_file' => 'Chlamydomonas_reinhardtii_v5.6.nsq',
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        [
          'expected_exception' => "Invalid value for parameter 'blast_program' when creating a new BLAST job. The value supplied was: tpblastn",
        ],
      ],
      'missing target database' => [
        [
          'blast_program' => 'blastn',
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        [
          'expected_exception' => "Missing required parameter 'target_blastdb' or 'target_file' when creating a new BLAST job.",
        ],
      ],
      'invalid target database' => [
        [
          'blast_program' => 'blastn',
          'target_blastdb' => 'A123450',
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        [
          'expected_exception' => "Invalid value for parameter 'target_blastdb' when creating a new BLAST job. The value supplied was: A123450",
        ],
      ],
      'missing query file' => [
        [
          'blast_program' => 'blastn',
          'target_blastdb' => 123450,
          'target_file' => 'Chlamydomonas_reinhardtii_v5.6.nsq',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        [
          'expected_exception' => "Missing required parameter 'query_file' when creating a new BLAST job.",
        ],
      ],
      'query file does not exist' => [
        [
          'blast_program' => 'blastn',
          'target_blastdb' => 123450,
          'target_file' => 'Chlamydomonas_reinhardtii_v5.6.nsq',
          'query_file' => 'Chlamydomonas.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        [
          'expected_exception' => "The value supplied for parameter 'query_file' does not exist. The value supplied was: modules/contrib/tripal_blast/tests/fixtures/Chlamydomonas_reinhardtii_v5.6/Chlamydomonas.fasta",
        ],
      ],
    ];
  }

  /**
   * Tests the errors thrown by createBlastJob() method.
   *
   * @param array $job_parameters
   *   An array containing the parameters for createBlastJob.
   * @param array $results
   *   An array containig the expected results.
   *
   * @dataProvider provideDataForTestCreateBlastJobErrors
   */
  #[DataProvider('provideDataForTestCreateBlastJobErrors')]
  public function testCreateBlastJobErrors(array $job_parameters, array $results) {
    $exception_message = 'NONE';
    $exception_caught = FALSE;

    foreach (['target_file', 'query_file', 'result_filestub'] as $file_path) {
      if (isset($job_parameters[$file_path])) {
        $job_parameters[$file_path] = $this->fixture_dir . '/' . $job_parameters[$file_path];
      }
    }

    $blast_job_service = $this->getBlastJobService();
    try {
      $blast_job_service->createBlastJob($job_parameters);
    }
    catch (\Exception $e) {
      $exception_caught = TRUE;
      $exception_message = $e->getMessage();
    }

    $this->assertTrue($exception_caught, "We expected an exception message when trying to create a blast job.");
    $this->assertSame(
      $results['expected_exception'],
      $exception_message,
      "We expected the exception to be {$results['expected_exception']}, but it was $exception_message."
    );
  }

  /**
   * Provides data for testCreateBlastJobBlastDb() method.
   *
   * @return array
   *   Each scenario contains an array with the following:
   *   - The value that's expected to be returned by the getDatabaseConfig().
   *   - An array containg the job parameter that are used as input for
   *     createBlastJob() method.
   *   - A string containing the expected exception.
   */
  public static function provideDataFortestCreateBlastJobBlastDb() {
    return [
      'target blastdb does not exist -> NULL' => [
        NULL,
        [
          'blast_program' => 'blastn',
          'target_blastdb' => 123450,
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        "The value supplied for parameter 'target_blastdb' does not exist. The value supplied was: 123450",
      ],
      'target blastdb does not exist -> invalid' => [
        [
          'id'  => 67890,
          'name' => 'Chlamydomonas reinhardtii Protein DB',
          'path'  => '/var/www/drupal/web/modules/contrib/tripal_blast/tests/fixtures/Chlamydomonas_reinhardtii_v5.6/Chlamydomonas_reinhardtii_v5.6_protein',
          'dbtype' => 'p',
          'db_regexp' => '^>.*$',
          'db_id' => 2,
          'db_linkout_type' => 'tripal_blast.linkout_service:none',
        ],
        [
          'blast_program' => 'blastn',
          'target_blastdb' => 67890,
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
        "The BLAST database specified by parameter 'target_blastdb' does not exist or is not readable. The value supplied was: 67890",
      ],
    ];
  }

  /**
   * Tests the BlastDB related errors thrown when createBlastJob() is called.
   *
   * @param mixed $value
   *   - Value expected to return by getDatabaseConfig method.
   * @param array $job_parameters
   *   - An array containing the parameters for createBlastJob.
   * @param string $expected_exception
   *   - Expected exception message.
   *
   * @return void
   *   No return value.
   *
   * @dataProvider provideDataFortestCreateBlastJobBlastDb
   */
  #[DataProvider('provideDataFortestCreateBlastJobBlastDb')]
  public function testCreateBlastJobBlastDb(mixed $value, array $job_parameters, string $expected_exception) {
    $blast_database_service = $this->getMockBuilder(TripalBlastDatabaseService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getDatabaseConfig'])
      ->getMock();

    $blast_database_service->method('getDatabaseConfig')->willReturn($value);
    $this->container->set('tripal_blast.database_service', $blast_database_service);

    $exception_message = 'NONE';
    $exception_caught = FALSE;

    foreach (['query_file', 'result_filestub'] as $file_path) {
      if (isset($job_parameters[$file_path])) {
        $job_parameters[$file_path] = $this->fixture_dir . '/' . $job_parameters[$file_path];
      }
    }

    $blast_job_service = $this->getBlastJobService();
    try {
      $blast_job_service->createBlastJob($job_parameters);
    }
    catch (\Exception $e) {
      $exception_caught = TRUE;
      $exception_message = $e->getMessage();
    }

    $this->assertTrue($exception_caught, "We expected an exception message when trying to create a blast job.");
    $this->assertSame(
      $expected_exception,
      $exception_message,
      "We expected the excpetion to be $expected_exception, but it was $exception_message."
    );
  }

  /**
   * Provides data for testCreateBlastJobWithDifferentFileTypes().
   *
   * @return array
   *   Each scenario is an array containing the following sub-arrays:
   *   - An array containing the inputs for different case scenarios.
   *   - An array containg the expected results.
   */
  public static function provideDataForTestCreateBlastJobWithDifferentFileTypes() {
    return [
      'blast type n' => [
        [
          'id'  => 123450,
          'name' => 'Chlamydomonas reinhardtii Nucleotide DB',
          'path'  => 'Chlamydomonas_reinhardtii_v5.6',
          'dbtype' => 'n',
          'db_regexp' => '^>.*$',
          'db_id' => 1,
          'db_linkout_type' => 'tripal_blast.linkout_service:none',
        ],
        [
          'blast_program' => 'blastn',
          'target_blastdb' => 123450,
          'query_file' => 'Chlamydomonas_gene.fasta',
          'result_filestub' => 'Chlamydomonas_reinhardtii_v5.6',
        ],
      ],
    ];
  }

  /**
   * Tests the createBlastJob method across different file types.
   *
   * @param array $config_vals
   *   - An array containing the values expected to return by getDatabaseConfig.
   * @param array $job_parameters
   *   - An array containing the parameters for createBlastJob.
   *
   * @dataProvider provideDataForTestCreateBlastJobWithDifferentFileTypes
   */
  #[DataProvider('provideDataForTestCreateBlastJobWithDifferentFileTypes')]
  public function testCreateBlastJobWithDifferentFileTypes(array $config_vals, array $job_parameters) {
    $config_vals['path'] = $this->fixture_dir . '/' . $config_vals['path'];
    foreach (['query_file', 'result_filestub'] as $file_path) {
      if (isset($job_parameters[$file_path])) {
        $job_parameters[$file_path] = $this->fixture_dir . '/' . $job_parameters[$file_path];
      }
    }
    $blast_database_service = $this->getMockBuilder(TripalBlastDatabaseService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getDatabaseConfig'])
      ->getMock();
    $blast_database_service->method('getDatabaseConfig')->willReturn($config_vals);
    $this->container->set('tripal_blast.database_service', $blast_database_service);

    $blast_job_service = $this->getBlastJobService();
    $job_parameters = $blast_job_service->createBlastJob($job_parameters);

    $this->assertIsNumeric($job_parameters['job_id'], "The job_id returned from createBlastJob is not numeric.");
    $this->assertEquals(strlen($job_parameters['uuid']), 36, "The uuid returned from createBlastJob is not 36 characters long.");
    $job = $blast_job_service->jobsGetJobByJobId($job_parameters['job_id'], ['skip_file_check' => TRUE]);
    $this->assertIsObject($job, "Did not return a valid job object.");
  }

  /**
   * Provides data for testGetBlastCommandSimple() method.
   *
   * @return array
   *   Each scenario contains an array with the following:
   *   - options array containg the options provided as an input to
   *     getBlastCommand() method call.
   */
  public static function provideDataForTestGetBlastCommandSimple() {
    return [
      'without options' => [
        [
          'evalue' => '1e-5',
        ],
      ],
      'with options' => [
        [
          'gapopen' => '5_2',
          'evalue' => '1e-5',
        ],
      ],
    ];
  }

  /**
   * Test the getBlastCommand() method with simple inputs.
   *
   * @param array $options
   *   An array containing the options given to the getBlastCommand() method
   *   as a parameter.
   *
   * @dataProvider provideDataForTestGetBlastCommandSimple
   */
  #[DataProvider('provideDataForTestGetBlastCommandSimple')]
  public function testGetBlastCommandSimple(array $options) {
    $fixture_dir = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6';

    $query_file = $fixture_dir . '/Chlamydomonas_gene.fasta';
    $database_prefix = $fixture_dir . '/Chlamydomonas_reinhardtii_v5.6';

    $output_file = $this->prepareOutputFile();

    $config = \Drupal::configFactory()->getEditable('tripal_blast.settings');
    $config->set('tripal_blast_config_general.path', '/usr/local/bin/')
      ->set('tripal_blast_config_general.threads', 1)
      ->save();

    $blast_path = \Drupal::config('tripal_blast.settings')
      ->get('tripal_blast_config_general.path');

    $blast_job_service = $this->getBlastJobService();
    [$blast_cmd, $blast_formatter_command] = $blast_job_service->getBlastCommand('blastn', $query_file, $database_prefix, $output_file, $options);

    $this->assertNotNull($blast_cmd, "We expected a valid blast command but it was null.");
    $this->assertNotNull($blast_formatter_command, "We expected a valid blast formatter command but it was null.");
    $this->assertStringContainsString($blast_path . 'blastn', $blast_cmd, "The expected executable path is not in the blast command.");
    $this->assertStringContainsString($blast_path . 'blast_formatter', $blast_formatter_command, "The expected executable formatter path is not in the blast command.");
    $this->assertStringContainsString("-query", $blast_cmd, "The expected -query flag is not in the blast command.");
    $this->assertStringContainsString("-db", $blast_cmd, "The -db flag is not in the blast command.");
    $this->assertStringContainsString("-out", $blast_cmd, "The expected -out flag is not in the blast command.");
  }

  /**
   * Tests the executable errors  thrown by getBlastCommand().
   */
  public function testExecutableErrorsInGetBlastCommand() {
    $fixture_dir = $this->module_path . '/tests/fixtures/Chlamydomonas_reinhardtii_v5.6';

    $query_file = $fixture_dir . '/Chlamydomonas_gene.fasta';
    $database_prefix = $fixture_dir . '/Chlamydomonas_reinhardtii_v5.6';

    $temp_dir = sys_get_temp_dir() . '/tripal_blast_runjob_' . uniqid();
    mkdir($temp_dir, 0755, TRUE);

    $config = \Drupal::configFactory()->getEditable('tripal_blast.settings');
    $config->set('tripal_blast_config_general.path', '/usr/bin/')
      ->set('tripal_blast_config_general.threads', 1)
      ->save();

    $output_file = $this->prepareOutputFile();
    $options = ['evalue' => '1e-5'];

    $exception_message = 'NONE';
    $exception_caught = FALSE;

    $blast_job_service = $this->getBlastJobService();
    try {
      $blast_job_service->getBlastCommand('blastn', $query_file, $database_prefix, $output_file, $options);
    }
    catch (\Exception $e) {
      $exception_caught = TRUE;
      $exception_message = $e->getMessage();
    }

    $this->assertTrue($exception_caught, "We expected an exception message when trying to get the blast command.");
    $this->assertSame("Unable to find the BLAST executable (i.e.: /usr/bin/blastn). This can be changed in the admin settings; you supplied: /usr/bin/blastn", $exception_message, "We expected the excpetion to start with 'Unable to find the BLAST executable (i.e.: /usr/bin/blastn).', but it was $exception_message.");
  }

  /**
   * Tests the executable errors  thrown by getBlastCommand() for the formatter.
   */
  public function testExecutableFormatterError() {
    $query_file = $this->fixture_dir . '/Chlamydomonas_gene.fasta';
    $database_prefix = $this->fixture_dir . '/Chlamydomonas_reinhardtii_v5.6';

    $config = \Drupal::configFactory()->getEditable('tripal_blast.settings');
    $config->set('tripal_blast_config_general.path', '/usr/local/')
      ->set('tripal_blast_config_general.threads', 1)
      ->save();
    $output_file = $this->prepareOutputFile();

    $options = ['evalue' => '1e-5'];

    $exception_message = 'NONE';
    $exception_caught = FALSE;

    $blast_job_service = $this->getBlastJobService();
    try {
      $blast_job_service->getBlastCommand('bin/blastn', $query_file, $database_prefix, $output_file, $options);
    }
    catch (\Exception $e) {
      $exception_caught = TRUE;
      $exception_message = $e->getMessage();
    }

    $this->assertTrue($exception_caught, "We expected an exception message when trying to get the blast command.");
    $this->assertSame("Unable to find the BLAST Formatter executable (i.e.: /usr/bin/blast_formatter). This can be changed in the admin settings; you supplied: /usr/local/blast_formatter", $exception_message, "We expected the excpetion to start with 'Unable to find the BLAST executable (i.e.: /usr/bin/blastn).', but it was $exception_message.");
  }

  /**
   * Provides data for testJobsFormatQueryHeaders() method.
   *
   * @return array
   *   Each scenario is an array containing the following:
   *   - A string containing the file name to be used as input.
   *   - A string containing the expected result string.
   */
  public static function provideDataForTestJobsFormatQueryHeaders() {
    return [
      'file with one header' => [
        'file' => 'Chlamydomonas_gene.fasta',
        'expected_result' => 'Cre08.g358567.t1.1 pacid=30773354 polypeptide=Cre08.g358567.t1.1 locus=Cre08.g358567 ID=Cre08.g358567.t1.1.v5.5 annot-version=v5.5',
      ],
      'empty file' => [
        'file' => 'Chlamydomonas_gene_empty.fasta',
        'expected_result' => 'Unnamed Query',
      ],
      'file with more than one header' => [
        'file' => 'Chlamydomonas_gene_multiple_headers.fasta',
        'expected_result' => '2 queries including "Cre08.g358567.t1.1 pacid=30773354 polypeptide=Cre08.g358567.t1.1 locus=Cre08.g358567 ID=Cre08.g358567.t1.1.v5.5 annot-version=v5.5"',
      ],
    ];
  }

  /**
   * Tests the jobsFormatQueryHeaders() method.
   *
   * This uses FASTA files with different numbers of headers.
   *
   * @param string $file
   *   A string containing the input file name.
   * @param string $expected_result
   *   A string containing the expected result.
   *
   * @dataProvider provideDataForTestJobsFormatQueryHeaders
   */
  #[DataProvider('provideDataForTestJobsFormatQueryHeaders')]
  public function testJobsFormatQueryHeaders(string $file, string $expected_result) {
    $file = $this->fixture_dir . '/' . $file;
    $blast_job_service = $this->getBlastJobService();
    $result = $blast_job_service->jobsFormatQueryHeaders($file);
    $this->assertSame($expected_result, $result, "The resulted string from jobsFormatQueryHeaders() method does not match the expected string  $expected_result.");
  }

}
