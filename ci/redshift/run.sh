#!/usr/bin/env bash
# The live Redshift workflow's AWS steps (.github/workflows/redshift.yml):
#
#   run.sh sweep   delete every run's stack an earlier run left behind
#   run.sh up      create this run's stack (ci/redshift/stack.yml), cap its
#                  compute, create the database, and hand the test its names
#   run.sh down    empty the bucket and delete this run's stack
#
# $STACK names this run's stack. Every name and ARN AWS gives back is masked
# (::add-mask::) before anything can print it; nothing here echoes a command.
#
# OWA_CI_REDSHIFT_CAPACITY     the workgroup's RPUs, 4 by default
# OWA_CI_REDSHIFT_LIMIT_HOURS  the RPU-hours a day after which Redshift
#                              switches the workgroup off, 1 by default

set -euo pipefail

PREFIX=owa-ci-redshift-run-

mask() {
    if [ -n "${1:-}" ] && [ "$1" != "None" ]; then
        echo "::add-mask::$1"
    fi
}

output() {
    aws cloudformation describe-stacks --stack-name "$1" \
        --query "Stacks[0].Outputs[?OutputKey=='$2'].OutputValue" --output text
}

# Why a stack failed, by resource, and the stack's own reason for rolling back:
# the account id in any ARN is already masked.
failures() {
    aws cloudformation describe-stack-events --stack-name "$1" \
        --query 'StackEvents[?contains(ResourceStatus, `FAILED`) || ResourceStatus == `ROLLBACK_IN_PROGRESS`].[LogicalResourceId, ResourceStatusReason]' \
        --output text | head -20 || true
}

delete_stack() {
    local stack="$1" bucket

    bucket=$(output "$stack" Bucket 2>/dev/null || true)
    mask "$bucket"

    if [ -n "$bucket" ] && [ "$bucket" != "None" ]; then
        aws s3 rm "s3://$bucket" --recursive --quiet > /dev/null 2>&1 || true
    fi

    aws cloudformation delete-stack --stack-name "$stack"

    if ! aws cloudformation wait stack-delete-complete --stack-name "$stack"; then
        echo "Deleting $stack did not finish:"
        failures "$stack"
        return 1
    fi
}

# One SQL statement through the Data API, waited for.
sql() {
    local workgroup="$1" database="$2" secret="$3" statement="$4" id status

    id=$(aws redshift-data execute-statement --workgroup-name "$workgroup" --database "$database" \
        --secret-arn "$secret" --sql "$statement" --query Id --output text) || return 1

    for _ in $(seq 1 120); do
        status=$(aws redshift-data describe-statement --id "$id" --query Status --output text)

        case "$status" in
            FINISHED) return 0 ;;
            FAILED|ABORTED)
                aws redshift-data describe-statement --id "$id" --query Error --output text
                return 1 ;;
        esac

        sleep 5
    done

    echo "The statement did not finish in ten minutes."
    return 1
}

case "${1:-}" in

    sweep)
        for stack in $(aws cloudformation list-stacks \
                --stack-status-filter CREATE_IN_PROGRESS CREATE_COMPLETE CREATE_FAILED ROLLBACK_COMPLETE \
                    ROLLBACK_FAILED DELETE_FAILED UPDATE_COMPLETE UPDATE_ROLLBACK_COMPLETE \
                --query "StackSummaries[?starts_with(StackName, '$PREFIX')].StackName" --output text); do

            if [ "$stack" != "$STACK" ]; then
                echo "Deleting $stack, left by an earlier run."
                delete_stack "$stack" || true
            fi
        done
        ;;

    up)
        if ! aws cloudformation deploy --stack-name "$STACK" --template-file ci/redshift/stack.yml \
                --capabilities CAPABILITY_NAMED_IAM --no-fail-on-empty-changeset \
                --parameter-overrides "Capacity=${OWA_CI_REDSHIFT_CAPACITY:-4}" > /dev/null; then
            echo "Creating $STACK failed:"
            failures "$STACK"
            exit 1
        fi

        workgroup=$(output "$STACK" Workgroup)
        bucket=$(output "$STACK" Bucket)
        role=$(output "$STACK" CopyRoleArn)
        # CloudFormation does not return the admin secret Redshift made; the namespace does.
        secret=$(aws redshift-serverless get-namespace --namespace-name "$STACK" \
            --query namespace.adminPasswordSecretArn --output text)

        for value in "$workgroup" "$bucket" "$role" "$secret"; do
            mask "$value"
        done

        arn=$(output "$STACK" WorkgroupArn)
        mask "$arn"

        # The run's ceiling: RPU-hours a day, after which the workgroup is switched off.
        aws redshift-serverless create-usage-limit --resource-arn "$arn" --usage-type serverless-compute \
            --amount "${OWA_CI_REDSHIFT_LIMIT_HOURS:-1}" --period daily --breach-action deactivate > /dev/null

        # As the Redshift page asks a database to be made: text compared as MySQL compares it.
        sql "$workgroup" dev "$secret" 'CREATE DATABASE owa COLLATE CASE_INSENSITIVE'

        # The tests start once the workgroup is available and answers in the new database.
        ready=
        for _ in $(seq 1 30); do
            status=$(aws redshift-serverless get-workgroup --workgroup-name "$workgroup" \
                --query workgroup.status --output text)

            if [ "$status" = AVAILABLE ] && sql "$workgroup" owa "$secret" 'SELECT 1' > /dev/null 2>&1; then
                ready=1
                break
            fi

            sleep 10
        done

        if [ -z "$ready" ]; then
            echo "The workgroup did not answer in five minutes: $status."
            exit 1
        fi

        {
            echo "OWA_TEST_REDSHIFT_WORKGROUP=$workgroup"
            echo "OWA_TEST_REDSHIFT_DATABASE=owa"
            echo "OWA_TEST_REDSHIFT_SECRET=$secret"
            echo "OWA_TEST_REDSHIFT_BUCKET=$bucket"
            echo "OWA_TEST_REDSHIFT_COPY_ROLE=$role"
            echo "OWA_TEST_REDSHIFT_REGION=$AWS_REGION"
        } >> "$GITHUB_ENV"
        ;;

    down)
        if aws cloudformation describe-stacks --stack-name "$STACK" > /dev/null 2>&1; then
            echo "Workgroup status: $(aws redshift-serverless get-workgroup --workgroup-name "$STACK" \
                --query workgroup.status --output text 2>/dev/null || echo none)"
            delete_stack "$STACK"
        fi
        ;;

    *)
        echo "Usage: run.sh sweep|up|down" >&2
        exit 2
        ;;
esac
