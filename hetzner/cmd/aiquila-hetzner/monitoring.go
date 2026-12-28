// SPDX-License-Identifier: MIT

package main

import (
	"fmt"
	"os"
	"strings"
	"time"

	"github.com/elgorro/aiquila/hetzner/internal/provision"
	xssh "golang.org/x/crypto/ssh"
)

const (
	prometheusConfigPath = "/opt/aiquila/monitoring/prometheus.yml"
	// monitoringServices are the services of the compose files' monitoring profile.
	monitoringServices = "node-exporter cadvisor prometheus grafana"
)

// metricsSubnet is the aiq-metrics network of the stacks with Nextcloud, as
// fixed in their compose files. Only Prometheus and Nextcloud are on it.
const metricsSubnet = "172.31.250.0/28"

// allowMetricsScript lets Prometheus read Nextcloud's /metrics. It runs in the
// Nextcloud container and may run again. The entry has a key of its own, so an
// admin's entries stay; setting the list replaces Nextcloud's default, so the
// loopback ranges are written when there is no list yet.
const allowMetricsScript = `if ! php occ config:system:get openmetrics_allowed_clients >/dev/null 2>&1; then
  php occ config:system:set openmetrics_allowed_clients 0 --value="127.0.0.0/16"
  php occ config:system:set openmetrics_allowed_clients 1 --value="::1/128"
fi
php occ config:system:set openmetrics_allowed_clients aiquila-prometheus --value="` + metricsSubnet + `"
`

// allowMetrics runs allowMetricsScript on a running stack with Nextcloud, once
// the container answers: a recreated one may still be copying files.
func allowMetrics(sshClient *xssh.Client) error {
	fmt.Println("\n── Allowing Prometheus to read Nextcloud's metrics")
	run := func(cmd string) (string, error) { return provision.RunCommand(sshClient, cmd) }
	if err := waitHealthy(run, "aiq-nc", 10*time.Minute); err != nil {
		return err
	}
	out, err := provision.RunCommand(sshClient,
		"cd /opt/aiquila && docker compose exec -T -u www-data nc bash -c "+shellQuote("set -e\n"+allowMetricsScript)+" 2>&1")
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("set openmetrics_allowed_clients: %w", err)
	}
	fmt.Print(out)
	return nil
}

// checkMetrics fetches Nextcloud's /metrics the way Prometheus does. A refused
// scrape shows up nowhere else, so it is worth a warning.
func checkMetrics(sshClient *xssh.Client) {
	out, err := provision.RunCommand(sshClient,
		"cd /opt/aiquila && docker compose --profile monitoring exec -T prometheus wget -qO /dev/null http://nc-metrics/metrics 2>&1")
	if err != nil {
		fmt.Fprintf(os.Stderr, "  Warning: Prometheus cannot read Nextcloud's /metrics: %s\n", strings.TrimSpace(out))
		return
	}
	fmt.Println("  Prometheus can read Nextcloud's /metrics.")
}

// monitoringRunning says whether the server runs the monitoring profile.
func monitoringRunning(sshClient *xssh.Client) bool {
	out, _ := provision.RunCommand(sshClient,
		"docker ps -q --filter name=aiq-grafana 2>/dev/null")
	return strings.TrimSpace(out) != ""
}

// startMonitoring starts the monitoring profile next to a running stack.
func startMonitoring(sshClient *xssh.Client) error {
	fmt.Println("\n── Starting monitoring (Prometheus + Grafana)")
	out, err := provision.RunCommand(sshClient,
		"cd /opt/aiquila && docker compose --profile monitoring up -d "+monitoringServices+" 2>&1")
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose up (monitoring): %w", err)
	}
	fmt.Print(out)
	return nil
}

// stopMonitoring removes the monitoring containers and keeps their volumes.
// `up --remove-orphans` leaves the containers of a disabled profile running.
func stopMonitoring(sshClient *xssh.Client) error {
	fmt.Println("\n── Removing monitoring (its data volumes are kept)")
	out, err := provision.RunCommand(sshClient,
		"cd /opt/aiquila && docker compose --profile monitoring rm -sf "+monitoringServices+" 2>&1")
	if err != nil {
		fmt.Fprintln(os.Stderr, out)
		return fmt.Errorf("docker compose rm (monitoring): %w", err)
	}
	fmt.Print(out)
	return nil
}

// grafanaSummaryLine is the Grafana line of a summary, or "" without monitoring.
func grafanaSummaryLine(monitoring bool, domain string) string {
	if !monitoring {
		return ""
	}
	return fmt.Sprintf("  Grafana:    https://%s/grafana  (user admin, password: GRAFANA_PASSWORD in /opt/aiquila/.env)\n", domain)
}
