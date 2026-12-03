# Unit tests

Unit tests must not start or mock the ExFace Workbench. A real, unstarted Workbench may supply local
services without accessing a database or persisted metamodel. Tests cover code exercised through
plain values, reflection, or narrow interface mocks. Put unit test classes below `Tests/PHPUnit/Unit` and
name them with the `Test.php` suffix.

Run the suite from the GenAI package directory:

```shell
phpunit --configuration phpunit.xml.dist --testsuite unit
```

Inside an ExFace installation, put the host's `vendor/bin` on `PATH`, or invoke its verified
PHPUnit launcher directly with the same arguments. The package uses `Tests/PHPUnit/bootstrap.php`
for both standalone and installed execution.

If a test needs application models, authentication, data access, or a configured Workbench, place it
with the relevant integration tests and use a real Workbench instead of mocking the container and its
service graph.