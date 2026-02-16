# Development Environment (Unified)

Unified monorepo combining infrastructure services (`devenv-base`) and the PHP/Apache application stack (`devenv-php`) into a single project.

## Quick Start

```bash
cp .env.example .env   # Adjust values as needed
make up                # Start base services (traefik, db, adminer, web)
make dev               # Start base + dev profile (adds mailhog)
```

## Services

### Always running (no profile)
| Service   | Description                              | URL                              |
|-----------|------------------------------------------|----------------------------------|
| **traefik** | Reverse proxy / router                 | `http://traefik.localhost`       |
| **web**   | PHP 7.4/8.3/8.4 + Apache (app container) | `http://localhost:8088`          |
| **db**    | MariaDB 11                               | `localhost:3306`                 |
| **adminer** | Database management UI                 | `http://adminer.localhost`       |

### Dev (profile: dev)
| Service    | Description           | URL                              |
|------------|-----------------------|----------------------------------|
| **mailhog** | SMTP testing UI      | `http://mailhog.localhost`       |

### Testing (profile: testing)
| Service          | Description              | URL                                  |
|------------------|--------------------------|--------------------------------------|
| **selenium**     | Selenium + Chrome (noVNC) | `http://selenium.localhost` (VNC: 7900) |
| **chromeheadless** | Browserless Chromium   | `http://chromeheadless.localhost`     |

### Observability (profile: observability)
| Service          | Description            | URL                              |
|------------------|------------------------|----------------------------------|
| **elasticsearch** | Search & analytics    | `http://es.localhost`            |
| **kibana**       | Elasticsearch UI       | `http://kibana.localhost`        |
| **apm-server**   | Application Performance | `http://apm.localhost`          |
| **filebeat**     | Log shipper            | -                                |
| **grafana**      | Dashboards & metrics   | `http://grafana.localhost`       |

### Monitoring (profile: monitoring)
| Service      | Description             | URL                              |
|--------------|-------------------------|----------------------------------|
| **portainer** | Docker management UI   | `http://portainer.localhost`     |
| **netdata**  | Real-time monitoring    | `http://netdata.localhost`       |

### Other (profile: caching, messaging, tools)
| Service              | Profile    | Description         |
|----------------------|------------|---------------------|
| **redis**            | caching    | In-memory cache     |
| **rabbitmq**         | messaging  | Message broker      |
| **docker-socket-proxy** | tools   | Secure Docker API proxy |

## Makefile Targets

Run `make help` for a full list. Summary:

### Lifecycle
| Target     | Description                                     |
|------------|-------------------------------------------------|
| `make up`  | Start base services (traefik, db, adminer, web) |
| `make down` | Stop and remove all services                   |
| `make restart` | Restart all running services                |
| `make ps`  | Show running containers                          |
| `make logs` | Tail logs from all services                     |
| `make build` | Build the web image                            |

### Profiles
| Target             | Description                                          |
|--------------------|------------------------------------------------------|
| `make dev`         | Base + dev profile (mailhog)                         |
| `make observability` | Base + observability (ES, Kibana, APM, Filebeat, Grafana) |
| `make testing`     | Base + testing (selenium, chromeheadless)             |
| `make monitoring`  | Base + monitoring (portainer, netdata)                |
| `make full`        | Start all profiles                                   |

### PHP / Web
| Target        | Description                          |
|---------------|--------------------------------------|
| `make shell`  | Open a bash shell in the web container |
| `make xon`    | Enable Xdebug                        |
| `make xoff`   | Disable Xdebug                       |
| `make mysql`  | Open a MySQL client shell            |
| `make vhosts` | List Apache vhosts                   |

### Projects
| Target         | Description                          |
|----------------|--------------------------------------|
| `make clone`   | Clone & bootstrap a project          |
| `make laravel` | Create a new Laravel 12 project      |

### Database
| Target            | Description                      |
|-------------------|----------------------------------|
| `make save-db`    | Snapshot the database volume     |
| `make restore-db` | Restore a database snapshot      |

### Destruction
| Target              | Description                              |
|---------------------|------------------------------------------|
| `make destroy`      | Remove all containers, networks, volumes |
| `make destroy-hard` | Full wipe (+ images)                     |
| `make clean`        | Docker system prune                      |

## Chrome Headless

### Generating PDF from a URL
```sh
curl -X POST "http://localhost:3001/chromium/pdf?token=super-secret-token" \
  -H "Content-Type: application/json" \
  -d '{
    "url": "https://example.com",
    "options": {
      "printBackground": true,
      "format": "A4"
    }
  }' \
  --output output.pdf
```

### Generating a screenshot
```sh
curl -X POST "http://localhost:3001/screenshot?token=super-secret-token" \
  -H "Content-Type: application/json" \
  -d '{
    "url": "https://example.com",
    "options": {
      "fullPage": true,
      "type": "png"
    }
}' \
  --output screenshot.png
```

### Running a script
```sh
curl -X POST "http://localhost:3001/function?token=super-secret-token" \
  -H "Content-Type: application/javascript" \
  --data-binary @assets/browserless-examples/demo-react-api.js \
  --output out.pdf
```
