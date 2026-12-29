#!/usr/bin/env bash
# The live Redshift workflow's AWS steps (.github/workflows/redshift.yml):
#
#   run.sh sweep   delete every run's workgroup, namespace and stack an
#                  earlier run left behind
#   run.sh up      create this run's network and bucket (ci/redshift/stack.yml),
#                  then its namespace, workgroup, usage limit and database
#                  with cmd=redshift-provision in the scratch install, and hand
#                  the test its names
#   run.sh down    delete this run's workgroup and namespace, empty the
#                  bucket and delete the stack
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

# A run's workgroup, then its namespace, each waited for until it is gone:
# the stack's subnets cannot go while the workgroup's network interfaces stay.
delete_redshift() {
    local name="$1"

    if aws redshift-serverless get-workgroup --workgroup-name "$name" > /dev/null 2>&1; then
        aws redshift-serverless delete-workgroup --workgroup-name "$name" > /dev/null || true

        for _ in $(seq 1 90); do
            aws redshift-serverless get-workgroup --workgroup-name "$name" > /dev/null 2>&1 || break
            sleep 10
        done
    fi

    if aws redshift-serverless get-namespace --namespace-name "$name" > /dev/null 2>&1; then
        aws redshift-serverless delete-namespace --namespace-name "$name" > /dev/null || true

        for _ in $(seq 1 90); do
            aws redshift-serverless get-namespace --namespace-name "$name" > /dev/null 2>&1 || break
            sleep 10
        done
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
                delete_redshift "$stack"
                delete_stack "$stack" || true
            fi
        done

        # A namespace whose stack is already gone.
        for name in $(aws redshift-serverless list-namespaces \
                --query "namespaces[?starts_with(namespaceName, '$PREFIX')].namespaceName" --output text); do

            if [ "$name" != "$STACK" ]; then
                echo "Deleting namespace $name, left by an earlier run."
                delete_redshift "$name"
            fi
        done
        ;;

    up)
        if ! aws cloudformation deploy --stack-name "$STACK" --template-file ci/redshift/stack.yml \
                --no-fail-on-empty-changeset > /dev/null; then
            echo "Creating $STACK failed:"
            failures "$STACK"
            exit 1
        fi

        bucket=$(output "$STACK" Bucket)
        subnets=$(output "$STACK" Subnets)
        group=$(output "$STACK" SecurityGroup)

        for value in "$bucket" "$group" "$subnets" ${subnets//,/ }; do
            mask "$value"
        done

        # As an operator sets it up: the module active, then every step given.
        php cli.php cmd=activate module=redshift > /dev/null

        # bucket=none: the stack made this run's bucket with its own lifecycle
        # rule, and the test sets it on the AWS page (OWA_TEST_REDSHIFT_BUCKET).
        if ! php cli.php cmd=redshift-provision region="$AWS_REGION" namespace="$STACK" workgroup="$STACK" \
                database=owa capacity="${OWA_CI_REDSHIFT_CAPACITY:-4}" max-capacity=same subnets="$subnets" \
                security-group="$group" limit="${OWA_CI_REDSHIFT_LIMIT_HOURS:-1}" bucket=none > provision.log 2>&1; then
            echo "cmd=redshift-provision failed:"
            cat provision.log
            rm -f provision.log
            exit 1
        fi

        rm -f provision.log

        # For the bench, which logs in as the admin.
        secret=$(aws redshift-serverless get-namespace --namespace-name "$STACK" \
            --query namespace.adminPasswordSecretArn --output text)
        mask "$secret"

        # The tests start once the new database answers.
        ready=
        for _ in $(seq 1 30); do
            if sql "$STACK" owa "$secret" 'SELECT 1' > /dev/null 2>&1; then
                ready=1
                break
            fi

            sleep 10
        done

        if [ -z "$ready" ]; then
            echo "The database did not answer in five minutes."
            exit 1
        fi

        {
            echo "OWA_TEST_REDSHIFT_WORKGROUP=$STACK"
            echo "OWA_TEST_REDSHIFT_DATABASE=owa"
            echo "OWA_TEST_REDSHIFT_SECRET=$secret"
            echo "OWA_TEST_REDSHIFT_BUCKET=$bucket"
            echo "OWA_TEST_REDSHIFT_REGION=$AWS_REGION"
        } >> "$GITHUB_ENV"
        ;;

    down)
        echo "Workgroup status: $(aws redshift-serverless get-workgroup --workgroup-name "$STACK" \
            --query workgroup.status --output text 2>/dev/null || echo none)"
        delete_redshift "$STACK"

        if aws cloudformation describe-stacks --stack-name "$STACK" > /dev/null 2>&1; then
            delete_stack "$STACK"
        fi
        ;;

    *)
        echo "Usage: run.sh sweep|up|down" >&2
        exit 2
        ;;
esac
