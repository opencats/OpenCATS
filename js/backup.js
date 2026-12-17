/*
 * OpenCATS
 *
 * Portions Copyright (C) 2005-2007 Cognizo Technologies, Inc.
 * Originally released as part of CATS Standard Edition under the
 * CATS Public License 1.1a.
 *
 * See LICENSE.md.
 */

// FIXME: Clean me up.

var response;
var backingUp = false;

/* Calls settings -> backup.  startBackup will output JS. */
function startBackup(AJAXFunction, extraPOSTData)
{
    document.getElementById("backupRunning").style.display = "";
    document.getElementById("progress").innerHTML = "";
    
    
    var htmlObjectID = "tempJs";
    var http = AJAX_getXMLHttpObject();
    
    /* Build HTTP POST data. */
    var POSTData = "";
    POSTData += "&a=start";
    POSTData += extraPOSTData;

    /* Anonymous callback function triggered when HTTP response is received. */
    var callBack = function ()
    {
        if (http.readyState != 4)
        {
            return;
        }

        if (http.status == 409)
        {
            setStatus(http.responseText);
            return;
        }

        response = http.responseText;

        if (AJAX_isPHPError(response))
        {
            alert("PHP Error: " + response);
            return;
        }

        document.getElementById(htmlObjectID).innerHTML = response;
        execJS(response);
    }

    AJAX_callCATSFunction(
        http,
        AJAXFunction,
        POSTData,
        callBack,
        0,
        null,
        false,
        true
    );
}

function watchBackup(extraPOSTData, AJAXFunction)
{
    /* Set up display here. */
    var http = AJAX_getXMLHttpObject();

    /* Build HTTP POST data. */
    var POSTData = "";
    POSTData += "&a=backup";
    POSTData += extraPOSTData;

    var callback = function ()
    {
        if (http.readyState != 4)
        {
            return;
        }

        backingUp = false;
        if (http.status != 200)
        {
            setStatus(http.responseText || "The backup request failed.");
            return;
        }

        response = http.responseText;

        if (AJAX_isPHPError(response))
        {
            alert("PHP Error: " + response);
            return;
        }

        setProgress(1);
        backupFinished();
        
    }

    backingUp = true;

    AJAX_callCATSFunction(
        http,
        AJAXFunction,
        POSTData,
        callback,
        30 * 60 * 1000,
        null,
        false,
        true
    );

    refreshBackup(AJAXFunction);
}

/* Called by PHP to show what the progress is. */
function setStatus(theStatus)
{
    document.getElementById("backupRunning").style.display = "";
    document.getElementById("progress").textContent = "\u00a0" + theStatus;
}

function setProgress(theProgress)
{
    theProgress = Math.round(theProgress * 100);
    document.getElementById("progressBar").style.display = "";

    if (theProgress > 100)
    {
        return;
    }

    if (theProgress > 12)
    {
        document.getElementById("d1").innerHTML = parseInt(theProgress) + "%";
    }
    else
    {
        document.getElementById("d1").innerHTML = "";
    }

    if (theProgress > 0)
    {
        document.getElementById("d2").style.width = (theProgress * 3) + "px";
    }
}

function progressComplete(completedTasks)
{
    var table = document.createElement("table");
    for (var task of completedTasks)
    {
        var row = table.insertRow();
        var taskCell = row.insertCell();
        taskCell.style.width = "295px";
        taskCell.textContent = task;
        var result = row.insertCell();
        result.className = "passedText";
        result.textContent = "DONE";
    }
    document.getElementById("progressHistory").replaceChildren(table);
}

function refreshBackup(AJAXFunction)
{
    if (!backingUp)
    {
        return;
    }

    var http = AJAX_getXMLHttpObject();

    var handleResponse = function()
    {
        if (http.readyState != 4 || !backingUp)
        {
            return;
        }

        var status = http.response;
        if (http.status == 200 && status)
        {
            setStatus(status.status);
            setProgress(status.progress);
            progressComplete(status.completedTasks);
        }

        setTimeout(() => refreshBackup(AJAXFunction), 1000);
    }

    AJAX_callCATSFunction(http, AJAXFunction, "&a=progress", handleResponse, 0, null, true, true);
    http.responseType = "json";
}

function backupFinished()
{
    backingUp = false;

    setTimeout("alert(\"Backup Complete!\"); document.location.href = document.location.href+\" \";", 500);
}



