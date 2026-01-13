document.addEventListener('DOMContentLoaded', function () {
    let sendButton = document.getElementById('brikpanelSendButtonMostView');
    let dateSelect = document.getElementById('brikpanelDateSelectMostView');
    let brikpanelRadios = document.getElementById('brikpanelMostViewFilter');
    let brikpanelMostViewChart;
    let selectDates = [];
  
    // --- Flatpickr Date Picker
    flatpickr("#brikpanelDateSelectMostView", {
      mode: "range",
      dateFormat: "Y-m-d",
      onChange: function(dates) {
        if (dates.length === 2) {
          selectDates = dates.map(date => date.toLocaleDateString('sv-SE')); // ISO formatlı yerel tarih
        }
      }
    });
  
    // Initialize chart
    function initializeChart() {
        const ctx = document.getElementById('brikpanelMostViewChart').getContext('2d');
        brikpanelMostViewChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: [],
                datasets: [{
                    label: 'View Count',
                    data: [],
                    borderColor: 'rgb(0, 0, 0)',
                    backgroundColor: '#389b48',
                    borderWidth: 1
                }]
            },
            options: {
                scales: {
                  x: {
                    ticks: {
                      display: false // Remove labels on X axis
                    },
                    grid: {
                      drawTicks: false, // Remove small ticks on X axis
                      drawBorder: false // Remove X axis line
                    }
                  },
                  y: {
                    beginAtZero: true
                  }
                },
                interaction: {
                  mode: 'index', // Show only the relevant bar info on hover
                  intersect: false
                },
                plugins: {
                  tooltip: {
                    enabled: true // Show tooltip on hover
                  },
                  legend: {
                    display: false // Remove 'Customers' label above the chart
                  }
                }
              },
            });
          }
          initializeChart();
        
    // 📊 Update chart
    function updateChartData(response) {
        if (brikpanelMostViewChart) {
            const products = response.data.total || [];
            const labels = products.map(product => product.page_name);
            const data = products.map(product => product.visit_count);
  
            brikpanelMostViewChart.data.labels = labels;
            brikpanelMostViewChart.data.datasets[0].data = data;
            brikpanelMostViewChart.update();
        }
    }
  
    // 🔄 Reset chart
    function resetChartData() {
        if (brikpanelMostViewChart) {
            brikpanelMostViewChart.data.labels = [];
            brikpanelMostViewChart.data.datasets[0].data = [];
            brikpanelMostViewChart.update();
        }
    }
  
    // 📨 AJAX data fetch function
    function fetchData(filter, startDate = '', endDate = '') {
        let formDataMostView = new FormData();
        formDataMostView.append("action", "brikpanel_ajax_most_view");
        formDataMostView.append("filter", filter);
        formDataMostView.append("security", brikpanelAjax.nonce); // Nonce for security

        if (filter === "custom") {
            if (!startDate || !endDate) {
                alert('Please select a valid date range.');
                return;
            }
            formDataMostView.append('start_date', startDate);
            formDataMostView.append('end_date', endDate);
        }
  
        fetch(brikpanelAjax.ajax_url, { method: 'POST', body: formDataMostView })
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    updateChartData(response);
                } else {
                    resetChartData();
                }
            })
            .catch(() => {});
    }
  
    // 📅 When date filter changes
    brikpanelRadios.addEventListener('change', function () {
        let selectedFilter = document.querySelector('input[name="filterMostView"]:checked').value;
  
        if (selectedFilter === "custom") {
            dateSelect.style.display = '';
            sendButton.style.display = '';
            sendButton.onclick = function () {
                fetchData("custom", selectDates[0], selectDates[1]);
            };
        } else {
            dateSelect.style.display = 'none';
            sendButton.style.display = 'none';
            fetchData(selectedFilter);
        }
    });
  
    // Fetch "today" data on page load
    fetchData("today");

    // After page load and other event definitions, add at the bottom:
    setInterval(() => {
        // Get the current selected filter value
        let selectedFilter = document.querySelector('input[name="filterMostView"]:checked').value;

        // If custom is selected, use start and end dates for the request
        if (selectedFilter === "custom") {
          if (selectDates.length === 2) {
              fetchData("custom", selectDates[0], selectDates[1]);
          }
        } else {
          // Filters other than custom (today, yesterday, etc.)
          fetchData(selectedFilter);
        }
    }, 30000); // 30,000 ms = 30 seconds

});
