# Apache copied stale Composer packages over a fresh install

**December 19, 2026** · Resolved for Apache image builds

The `psr/http-message` upgrade exposed a gap between the version GigHive requested and the version PHP could load. Composer installed **2.0** from the lockfile. A later Docker `COPY` brought the repository's **1.1** files back into the same directory. A successful install and a correct lockfile could both coexist with stale code in the final image.

We fixed the build first, deployed it with 1.1, then tested the upgrade to 2.0 separately. That gave us a way to tell a packaging failure from an application compatibility problem. [Build fix #67](https://github.com/gighive/gighive/pull/67) · [Package upgrade #14](https://github.com/gighive/gighive/pull/14)

## Why there were two copies

GigHive's Composer project lives in `ansible/roles/docker/files/apache/webroot/`. Composer normally creates `vendor/` beside the project manifests. GigHive also tracks a copy of that generated directory in Git. The earliest repository snapshot already contained dependencies, and the single-webroot migration carried them forward. The history doesn't establish why the original copy was committed. [Initial layout](https://github.com/gighive/gighive/commit/7227907) · [Webroot migration](https://github.com/gighive/gighive/commit/f4f47be)

| Evidence | What it tells us |
| --- | --- |
| `composer.json` | Which version ranges GigHive accepts and how PHP should find application classes |
| `composer.lock` | Exact package versions selected for a reproducible install |
| Git's `webroot/vendor/` | Packages, executable tools, autoload files and metadata available immediately in a checkout |
| The running container's `vendor/` | Files PHP actually reads. `Composer\InstalledVersions` reports the installed metadata, and a runtime test exercises the code |

Docker merges copied directories into the destination. Matching files get overwritten and other files can survive. The result can even be a mixture of releases. Rebuilding without cache repeats the same copy order.

## How the build works now

The [Apache build context](../../ansible/roles/docker/files/apache/) starts one directory above `webroot/`. Its [.dockerignore](../../ansible/roles/docker/files/apache/.dockerignore) excludes `webroot/vendor/`. The repository copy stays available to checkout-based tools. The exclusion applies to files sent into the Docker build, so Composer can still create `vendor/` inside the image.

The [Dockerfile template](../../ansible/roles/docker/templates/Dockerfile.j2) performs these steps in order.

1. Copy `composer.json` and `composer.lock`. Run `composer install --no-dev --no-autoloader`. Docker can reuse this layer when only application code changes.
2. Copy the webroot and apply the GigHive overlay when selected. Check future overlays for any additional copies of `vendor/`.
3. Run `composer dump-autoload --no-dev --classmap-authoritative` after the final source files are in place. In authoritative mode, Composer treats a class missing from the map as absent. Generating the map early caused GigHive classes to fail to load in our test.

The weekly GitHub Actions Apache build also uses this context. The one-shot bundle assembles its inputs separately, so we added `.dockerignore` explicitly to the `gighive`, `gighive2` and `prod` bundle lists. We verified those entries. A complete one-shot installation remains untested for this fix.

## How to verify the next Composer update

### 1. Check the proposed versions and build the image

Review the manifest and lockfile diff together, including transitive changes. Rebase a dependency PR if it predates a build fix. Build the candidate image with the deployment context and run the PHP check below against it before deployment. For a standalone image, replace `docker exec -u www-data apacheWebServer php` with `docker run --rm --user www-data --entrypoint php IMAGE_TAG`.

### 2. Run the Ansible playbook separately

From `macbook2025`, with the candidate revision checked out, deploy to `gighive2`.

```bash
ansible-playbook -i ansible/inventories/inventory_gighive2.yml ansible/playbooks/site.yml --skip-tags vbox_provision,db_migrations,installation_tracking,one_shot_bundle,one_shot_bundle_archive,upload_tests,playwright_admin_tests
```

Check the recap for zero failures and unreachable hosts. This command skips bundle creation. The [post-build package summary](../../ansible/roles/post_build_checks/tasks/main.yml) reads the controller's lockfile. A successful `composer audit --locked` also describes the locked dependencies. Check the container directly to catch an overwrite.

### 3. Check the running container on gighive2

Run this on the Docker host. It compares each locked production package with Composer's installed metadata, then loads a GigHive class and constructs a Guzzle response as the web server user.

```bash
docker exec -u www-data apacheWebServer php -r '
require "/var/www/html/vendor/autoload.php";
$lock = json_decode(file_get_contents("/var/www/html/composer.lock"), true);
foreach ($lock["packages"] as $package) {
    $name = $package["name"];
    $actual = Composer\InstalledVersions::getPrettyVersion($name);
    if ($actual !== $package["version"]) {
        echo "$name mismatch: $actual\n";
        exit(1);
    }
}
echo count($lock["packages"]), " packages match\n";
var_dump(class_exists(Production\Api\Controllers\MediaController::class));
echo (new GuzzleHttp\Psr7\Response(200))->getStatusCode(), "\n";
'
```

Expect `bool(true)` and `200`. Treat `bool(false)` as a failed check even if PHP exits successfully. The count was 16 before the Swagger upgrade and 25 afterward. Future updates can change it. Confirm the target version against the PR as well, since an old image can agree with its own old lockfile.

```bash
docker exec apacheWebServer php -r 'require "/var/www/html/vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("psr/http-message"), PHP_EOL;'
```

### 4. Exercise the affected feature

For `psr/http-message`, open `https://dev.gighive.app/db/database.php?format=json` in an authenticated browser. Check `pagination` and `entries` against known media. A direct MP4 request can play successfully without exercising the PHP media list. Our test returned 17 records and the first entry matched the video we played.

## What the Swagger upgrade exposed

The same checkout and image can run different generators. The tracked checkout had Swagger PHP **5.8.3** while the upgraded image installed **7.15.0**. Opening Swagger UI only displays the previously generated YAML. Test regeneration as well. [Swagger upgrade #68](https://github.com/gighive/gighive/pull/68)

- Version 7 defaulted to OpenAPI 3.1 and removed four unreferenced schemas. The path count stayed at 18 while the schema count fell from 13 to 9. Disabling cleanup alone introduced duplicate server entries.
- `--mode classic --version 3.0.0` restored the original parsed document on version 7. Version 5 rejected `--mode`. The [generation script](../../ansible/roles/docker/files/apache/webroot/tools/generate-openapi.sh) reads Composer's installed major version and adds classic mode for version 7. Parsing help output failed under `composer -q openapi` because quiet mode suppressed the text.
- In a disposable checkout and image, run `composer openapi` and `composer -q openapi` from the webroot. Compare each generated document with the approved baseline after parsing YAML. Both modes passed on both versions. Verify all 18 paths and 13 schemas, especially `AiJob`, `GuestVideo`, `Tag` and `Tagging`. Revisit classic mode before moving to Swagger PHP 8.
- Swagger UI displayed `INVALID` even though local OpenAPI validation passed. The docs route requires authentication. We could not confirm whether the external validator could retrieve the document. See the [generation procedure](process_api_swagger_generation.md).

## Related lessons from the rollout

| Change | Test that answered the question |
| --- | --- |
| [MySQL image refresh #57](https://github.com/gighive/gighive/pull/57) | The same `8.4.13` tag had different image digests. Run the weekly workflow on the updated commit. Rerunning the old job scanned the old digest again. The MySQL OS gate went from 94 HIGH findings to zero, and all five jobs passed. Language-package findings can still appear in SARIF. |
| [Ansible controller #66](https://github.com/gighive/gighive/pull/66) | Test the Python 3.12 dependency set together, then run the playbook. Ansible 14.7.0 and Core 2.21.7 installed together. The playbook exposed string-valued rebuild flags that needed explicit boolean conversion. |
| [Azure CLI #61](https://github.com/gighive/gighive/pull/61) | The development VM playbook skips Azure CLI installation. A clean Python 3.12 Linux install with the Azure installer pins passed `pip check`, reported CLI 2.94.1 and loaded command help. Azure login and provisioning were outside that test. |

Removing `vendor/` from Git is a separate decision. Before doing so, identify every checkout-based command that expects `vendor/autoload.php` or `vendor/bin/` to exist, document the install step, and test a clean checkout and one-shot bundle. The current Apache fix works with the tracked directory present.
