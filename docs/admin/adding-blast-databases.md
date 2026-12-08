
# Adding BLAST databases to your site

## Where will I store my compiled BLAST databases?

You can configure the path to the database to any path available on your webserver.

However, as an example for a basic setup, you could store your databases inside your
Drupal directory structure. For example, create the directory with this command:

`mkdir /var/www/drupal/web/sites/default/files/blastdbs`

And then place your compiled blast database files into this directory.

!!! hint
    If you want to follow along with our SwissProt example, you can download the Swissprot database compressed FASTA file with

    `cd /var/www/drupal/web/sites/default/files/blastdbs/`

    `wget ftp://ftp.ebi.ac.uk/pub/databases/uniprot/knowledgebase/uniprot_sprot.fasta.gz`

    Then compile the blast database

    `zcat uniprot_sprot.fasta.gz | makeblastdb -in - -dbtype prot -parse_seqids -hash_index -input_type fasta -title "UniProtKB/Swiss-Prot Release 2026_04 of 04-Nov-2026" -out uniprot_sprot`

## How do I add an external database to chado?

Although this step is optional, it is required if you want to be able to provide
links from blast hits to external databases.

Navigate to

**Tripal → Tripal Terms → Manage External Databases → + Add a new database**

Enter the name and description as appropriate.

Of the four fields here, the **Database URL Prefix** is the one that is necessary to create a linkout to a blast hit.

This prefix is used to construct a specific URL to a specific sequence based on a sequence identifier.

An example of a URL prefix for a protein sequence from NCBI:

```
https://www.ncbi.nlm.nih.gov/protein/
```

and when our identifier `AIL56045.1` is combined with this prefix, we get the desired specific URL:

```
https://www.ncbi.nlm.nih.gov/protein/AIL56045.1
```

In some cases, the identifier needs to be in an internal location within the URL.
For this case, use the `{accession}` token in the URL prefix. For example, if we want to link to
a plain-text FASTA sequence, we could use this as the URL prefix:

```
https://www.ncbi.nlm.nih.gov/protein/{accession}?report=fasta&format=text
```

As our example here, we will use the SwissProt database. If you want to follow along, enter these values:

| Form Field             | Value to enter                   |
|------------------------|----------------------------------|
| External Database Name | UniProtKB/Swiss-Prot             |
| Database Description   | UniProtKB/Swiss-Prot is the expertly curated component of UniProtKB (produced by the UniProt consortium). |
| Database URL           | https://expasy.org/sprot/        |
| Database URL Prefix    | https://www.uniprot.org/uniprot/ |

Here is the form ready to save for this example:

![Chado database add form with field information entered](admin-add-database-to-chado.png)

## How do I add a BLAST database to the list of available databases on my site?

Navigate to the configuration pages for this module:

**Tripal → Extensions → Tripal Blast**

and select **Tripal BLAST Databases**

Click on the **+ Add Tripal BLAST Database** button.

Fill in the **Tripal BLAST database name** field with an appropriate name.
It does not necessarily have to match the file name or the external database name.

Fill in the **Database source path** with the full path to your compiled blast database, but without the file extension.

Specify the **Database type** as appropriate.

### Specifying Linkout Information

The remaining fields are not required, but are recommended.
A Linkout allows a site user to click on the "hit" sequence ID in a blast result, and be
directed to a web site with information about that specific sequence.
To do this, a chado database record needs to be available for the external database.
See the section above for the method used to create the chado database record.

The **Extract Regular Expression** specifies how to extract the sequence identifier from the FASTA header information.
For example, a typical FASTA sequence header from NCBI

```
>AIL56045.1 maturase K (chloroplast) [Lens culinaris]
```

contains the unique identifier, followed by optional information which may include gene name, organism, and so on.

A simple regular expression to extract the sequence identifier is

```
/^(\S+)/
```

which will extract the first word in the header.
!!! Note
    The > character will not be present in the blast database so you do not need to consider it.

A more complex header from the SwissProt database may look like

```
>sp|Q8MCR6|MATK_LENCU Maturase K OS=Lens culinaris OX=3864 GN=matK PE=3 SV=1
```

A somewhat frightening regular expression to extract the `Q8MCR6` identifier from
in between the first two `|` characters would be

```
/^[^\|]*\|([^\|]+)\|/
```

The linkout type for a link to an external database is the **Basic Link** type.

The form filled out for our example:

![Blast database add form with field information entered](admin-add-query-database.png)

Once all the information is entered, click the **Save** button.

![List of configured blast databases](admin-query-databases.png)
