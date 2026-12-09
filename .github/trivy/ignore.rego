package trivy

import rego.v1

default ignore := false

# Kernel UAPI header: Kernel CVEs do affect the host kernel, not the container
ignore if input.PkgName == "linux-libc-dev"
