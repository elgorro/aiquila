// SPDX-License-Identifier: MIT

package templates

import (
	"os"
	"testing"
)

// The UAT mock model is a copy, because go:embed cannot reach outside the
// module. It must not drift from the one the dev stack and the upgrade test run.
func TestUATMockServerMatchesDockerMockLLM(t *testing.T) {
	want, err := os.ReadFile("../../docker/mock-llm/server.py")
	if err != nil {
		t.Fatal(err)
	}
	if UATMockServer != string(want) {
		t.Fatal("hetzner/docker/uat/mock-llm/server.py differs from docker/mock-llm/server.py: copy it over")
	}
}
