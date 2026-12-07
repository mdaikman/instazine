#pragma once

#include <limits>

#include "esp_log.h"
#include "freertos/FreeRTOS.h"
#include "freertos/task.h"

class StackMonitor
{
public:
    // Call from the task being measured.
    void sample(const char *checkpoint)
    {
        const UBaseType_t unused = uxTaskGetStackHighWaterMark(nullptr);
        if (unused >= lowest_reported_)
            return;

        lowest_reported_ = unused;
        ESP_LOGI("stack", "%s (%s): minimum unused stack %u bytes",
                 pcTaskGetName(nullptr), checkpoint,
                 static_cast<unsigned>(unused));
    }

private:
    UBaseType_t lowest_reported_ = std::numeric_limits<UBaseType_t>::max();
};
