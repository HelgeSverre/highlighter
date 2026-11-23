# One bucket per environment, with versioning.
terraform {
  required_version = ">= 1.6"
  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 5.0"
    }
  }
}

variable "environments" {
  type    = list(string)
  default = ["staging", "production"]
}

variable "retention_days" {
  type    = number
  default = 30
}

locals {
  prefix = "example-${terraform.workspace}"
  tags   = { managed_by = "terraform", team = "platform" }
}

resource "aws_s3_bucket" "assets" {
  for_each = toset(var.environments)
  bucket   = "${local.prefix}-${each.key}-assets"
  tags     = merge(local.tags, { environment = each.key })
}

resource "aws_s3_bucket_versioning" "assets" {
  for_each = aws_s3_bucket.assets
  bucket   = each.value.id

  versioning_configuration {
    status = var.retention_days > 0 ? "Enabled" : "Suspended" // keep history
  }
}

output "bucket_names" {
  value     = [for bucket in aws_s3_bucket.assets : bucket.bucket]
  sensitive = false
}

output "summary" {
  value = <<-EOT
    Buckets for ${join(", ", var.environments)}
    managed by Terraform
  EOT
}
