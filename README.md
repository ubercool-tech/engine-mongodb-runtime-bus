# engine-mongodb-runtime-bus

MongoDB storage and storage initialization for Engine Runtime Bus channels.

Requires PHP 8.4 or later and `ext-mongodb`.

From your application directory, add the GitHub repositories and install the package.

```sh
composer config repositories.engine-core vcs https://github.com/ubercool-tech/engine-core.git
composer config repositories.engine-lock vcs https://github.com/ubercool-tech/engine-lock.git
composer config repositories.engine-runtime-bus vcs https://github.com/ubercool-tech/engine-message-bus.git
composer config repositories.engine-mongodb vcs https://github.com/ubercool-tech/engine-mongodb.git
composer config repositories.engine-mongodb-runtime-bus vcs https://github.com/ubercool-tech/engine-mongodb-runtime-bus.git
composer require ubercool-tech/engine-mongodb-runtime-bus:^1.0.1
```

Licensed under the [MIT License](LICENSE).
