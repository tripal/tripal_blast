![Tripal Dependency](https://img.shields.io/badge/Tripal-4.0--alpha1-brightgreen)
![Development Status](https://img.shields.io/badge/Status-Active%20Development-orange)

**Developed by the University of Saskatchewan, Pulse Crop Bioinformatics team.**

## Introduction

This module provides a basic interface to allow your users to utilize your
server's NCBI BLAST+.

Specifically it provides blast program-specific forms (blastn, blastp, tblastn,
blastx are supported). In the future, there will be a single form where you
will be able to select either a nucleotide or a protein database to BLAST
against regardless of the type of query and it will decide which BLAST
program to use based on the combination of query/database type (ie: if you
selected a protein database on the nucleotide BLAST form then blastx would
be used).

BLAST submissions result in the creation of Tripal jobs which then need to run
from the command-line. This ensures that long running BLASTs will not cause
page time-outs but does add some management overhead and might result in longer
waits for users depending on how often you have cron set to run Tripal jobs.

The BLAST results page is an expandable summary table with each hit being
listed as a row in the table with query/hit/e-value information. The row can
then be expanded to include additional information including the alignment.
Download formats are allow users to download these results in the familiar
tabular, GFF3 or HTML NCBI formats.

## Upgrade to Tripal4 and Drupal11

This module is currently being actively upgraded to Drupal 11. **It should not
yet be installed on a production site and given to users ;-) but we're getting
there! For the current progress, check in the
[upgrade release milestone](https://github.com/tripal/tripal_blast/milestone/1)
to get an idea of the outstanding tasks needed to be fixed before release.

## Automated Testing

This package is dedicated to a high standard of automated testing. We use
PHPUnit for testing and CodeClimate to ensure good test coverage and maintainability.
There are more details on [our CodeClimate project page] describing our specific
maintainability issues and test coverage.

[![Maintainability](https://qlty.sh/gh/tripal/projects/tripal_blast/maintainability.svg)](https://qlty.sh/gh/tripal/projects/tripal_blast)
[![Code Coverage](https://qlty.sh/gh/tripal/projects/tripal_blast/coverage.svg)](https://qlty.sh/gh/tripal/projects/tripal_blast)

The following compatibility is proven via automated testing workflows.

![Tripal Version for following tests](https://img.shields.io/badge/Tripal-4.x--dev-green)

| PHP\Drupal | 11.4.x              | 11.5.x              | 12.0.x              |
|------------|---------------------|---------------------|---------------------|
| **PHP8.3** | ![Grid83-114-Badge] | ![Grid83-115-Badge] |                     |
| **PHP8.4** | ![Grid84-114-Badge] | ![Grid84-115-Badge] |                     |
| **PHP8.5** | ![Grid85-114-Badge] | ![Grid85-115-Badge] | ![Grid85-120-Badge] |
| **PHP8.6** |                     |                     | not yet supported   |


[Grid83-114-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.3_D11_4x.yml/badge.svg
[Grid83-115-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.3_D11_5x.yml/badge.svg

[Grid84-114-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.4_D11_4x.yml/badge.svg
[Grid84-115-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.4_D11_5x.yml/badge.svg

[Grid85-114-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.5_D11_4x.yml/badge.svg
[Grid85-115-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.5_D11_5x.yml/badge.svg
[Grid85-120-Badge]: https://github.com/tripal/tripal_blast/actions/workflows/MAIN-phpunit-php8.5_D12_0x.yml/badge.svg

## Docker

```
git clone https://github.com/tripal/tripal_blast.git
cd tripal_blast
docker build --tag=tripal/tripal_blast:latest .
docker run --publish=80:80 -tid --volume=`pwd`:/var/www/drupal/web/modules/contrib/tripal_blast tripal/tripal_blast:latest
```
