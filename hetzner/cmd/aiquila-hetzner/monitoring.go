// SPDX-License-Identifier: MIT

package main

import (
	"fmt"
	"os"
	"strings"

	"github.com/elgorro/aiquila/hetzner/internal/provision"
	xssh "golang.org/x/crypto/ssh"
)

const (
	prometheusConfigPath = "/opt/aiquila/monitoring/prometheus.yml"
	// monitoringServices are the services of the compose files' monitoring profile.
	monitoringServices = "node-exporter cadvisor prometheus grafana"
)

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
