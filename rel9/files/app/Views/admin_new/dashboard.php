<?php
use App\Models\UserModel;
$userModel = new UserModel();

$title  = match ($page_request ?? 'dashboard') {
    'dashboard'              => 'Admin Dashboard',
    'users'                  => 'Users',
    'view_user'              => 'User detail',
    'allVisitLogs'           => 'Visit logs',
    'rotator'                => 'Rotator',
    'visit_history'          => 'Visit history',
    'reports'                => 'Reports',
    'reports_by_date_range'  => 'Reports by date range',
    'purches_history'        => 'Purchase history',
    'free_report'            => 'Free report',
    'transaction_list'       => 'Transactions',
    'payments_recv'          => 'Payments received',
    'cc_payments'            => 'Credit card payments',
    'load_tree'              => 'Tree viewer',
    'set_popup'              => 'Popup settings',
    default                  => 'Admin',
};
$active = ($page_request ?? '') === 'dashboard' ? 'dashboard' : 'users';
include __DIR__ . '/_layout_top.php';
?>
<script type="text/javascript" src="https://www.gstatic.com/charts/loader.js"></script>
          <?php if ($page_request == 'dashboard') { ?>
            <div class="row g-3 mb-3">
                <div class="col-6 col-md-3">
                    <div class="card text-white clsBG_COL1 clsBorder_Radius h-100">
                        <div class="card-body">
                            <h4 class="card-title mb-0"><?= number_format($totalUsersCount) ?></h4>
                            <p class="card-text small text-white-50 mt-1">Total Users</p>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card text-white clsBG_COL3 clsBorder_Radius h-100">
                        <div class="card-body">
                            <h4 class="card-title mb-0"><?= number_format($activeUsersCount) ?></h4>
                            <p class="card-text small text-white-50 mt-1">Active Subscribers</p>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card text-white bg-info clsBorder_Radius h-100">
                        <div class="card-body">
                            <h4 class="card-title mb-0"><?= number_format($agentsCount) ?></h4>
                            <p class="card-text small text-white-50 mt-1">Total Agents</p>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card text-white bg-secondary clsBorder_Radius h-100">
                        <div class="card-body">
                            <h4 class="card-title mb-0"><?= number_format($convsCount) ?></h4>
                            <p class="card-text small text-white-50 mt-1">Conversations</p>
                        </div>
                    </div>
                </div>
            </div>
            <div class="row clsPAD_TOP20">
              <div class="col-md-12">
                <div class="card mb-3 clsBorder_Radius">
                  <div class="card-header">Recently Join Users</div>
                  <div class="table-responsive">
                    <table id="example1" class="table table-bordered table-striped dataTable dtr-inline" role="grid"
                      aria-describedby="example1_info">
                      <thead>
                        <th>userID</th>
                        <th>UserInfo</th>
                        <th>Package</th>

                        <th>Action</th>
                      </thead>
                      <tbody>
                        <?php
                        $users = json_decode(json_encode($users), true);
                        foreach ($users as $user) { ?>
                          <tr role="row" class="odd">
                            <td><?= $user['userID'] ?></td>
                            <td tabindex="0" class="sorting_1"><?= $user['username'] ?><br><?= $user['firstname'] ?>
                              <?= $user['lastname'] ?><br><?= $user['email'] ?><br>REF:<?= $user['refID'] ?>
                            </td>
                            <td>
                              <?php if (($user['marketing_plan'] ?? 0) > 0) {
                                echo '<button class="btn btn-success btn-sm">Active</button>';
                              } else {
                                echo '<button class="btn btn-danger btn-sm">InActive</button>';
                              } ?>
                            </td>

                            <td>
                              <div class="dropdown">
                                <button class="btn btn-info dropdown-toggle" id="<?= $user['userID'] ?>" type="button"
                                  data-bs-toggle="dropdown">
                                  Action
                                </button>
                                <ul class="dropdown-menu">
                                  <li><a class="dropdown-item"
                                      href="<?= base_url() ?>admin/all-users/<?= $user['userID'] ?>">View / Edit User</a>
                                  </li>
                                  <li><a class="dropdown-item"
                                      href="<?= base_url() ?>admin/transactions?user_id=<?= $user['userID'] ?>">View Transactions</a></li>
                                  <li><form method="post" action="<?= base_url() ?>admin/users/<?= $user['userID'] ?>/login-as" class="d-inline"><?= csrf_field() ?><button type="submit" class="dropdown-item"
                                      >Login As User</button></form></li>
                                </ul>
                              </div>
                            </td>
                          </tr>
                        <?php } ?>
                      </tbody>
                      <tfoot>
                      </tfoot>
                    </table>
                  </div>

                </div>
              </div>

              <div class="col-md-12">
                <div class="card mb-3 clsBorder_Radius">
                  <div class="card-header d-flex justify-content-between align-items-center">
                    Recent Transactions
                    <a href="<?= base_url() ?>admin/transactions" class="btn btn-sm btn-outline-primary">View all</a>
                  </div>
                  <div class="table-responsive">
                    <table class="table table-bordered table-striped mb-0">
                      <thead>
                        <th>Date</th>
                        <th>User</th>
                        <th>Type</th>
                        <th>Amount</th>
                      </thead>
                      <tbody>
                        <?php foreach ($purchases as $tx) { ?>
                          <?php
                            $typeLabels = ['activation'=>'New Sub','renewal'=>'Renewal','upgrade_delta'=>'Upgrade','downgrade_delta'=>'Downgrade','refund'=>'Refund'];
                            $typeBadge  = ['activation'=>'bg-success','renewal'=>'bg-info','upgrade_delta'=>'bg-primary','downgrade_delta'=>'bg-warning text-dark','refund'=>'bg-danger'];
                            $label = $typeLabels[$tx->event_type] ?? $tx->event_type;
                            $badge = $typeBadge[$tx->event_type]  ?? 'bg-secondary';
                          ?>
                          <tr>
                            <td><?= esc($tx->occurred_at) ?></td>
                            <td><a href="<?= base_url() ?>admin/all-users/<?= (int)$tx->userID ?>"><?= esc($tx->username) ?></a></td>
                            <td><span class="badge <?= $badge ?>"><?= $label ?></span></td>
                            <td>$<?= number_format($tx->amount_cents / 100, 2) ?></td>
                          </tr>
                        <?php } ?>
                        <?php if (empty($purchases)): ?>
                          <tr><td colspan="4" class="text-center text-muted py-3">No transactions yet</td></tr>
                        <?php endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div> <!--row-->

          <?php } else if ($page_request == 'allVisitLogs') { ?>
              <div class="row">
                <div class="col-md-12">
                  <div class="card  mb-3 clsBorder_Radius">
                    <div class="card-body clsBG_TRANS">
                      <h2 class="mb-4">Rotator Visits For All Users</h2>

                      <table id="example2" class="table table-bordered table-striped mt-4">
                        <thead>
                          <tr>
                            <th>User</th>
                            <th>Url</th>
                            <!--<th>Short Code</th>-->
                            <th>IP Address</th>
                            <th>Country</th>
                            <th>Visit Time</th>
                          </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($visit_logs as $log): ?>
                            <tr>
                              <td><?= esc($log['username']) ?></td>
                              <td><?= esc($log['url']) ?></td>
                              <!--<td><?= esc($log['short_code']) ?></td>-->
                              <td><?= esc($log['ip_address']) ?></td>
                              <td><?= esc($log['country']) ?></td>
                              <td><?= esc($log['visit_time']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                      </table>


                    </div>

                  </div>
                </div>
              </div>

          <?php } else if ($page_request == 'rotator') { ?>
                <div class="row">

                </div>
                <div class="row">
                  <div class="col-md-12">
                    <div class="card  mb-3 clsBorder_Radius">
                      <div class="card-body clsBG_TRANS">
                        <h2 class="mb-4">Rotator Links</h2>

                        <table id="example2" class="table table-bordered table-striped mt-4">
                          <thead class="table-dark">
                            <tr>
                              <th>ID</th>
                              <th>Short URL</th>
                              <th>Original URL</th>
                              <th>Clicks</th>
                              <th>remain_clicks</th>
                              <th>Created At</th>
                              <th>History</th>
                            </tr>
                          </thead>
                          <tbody>
                        <?php foreach ($links as $link): ?>
                              <tr>
                                <td><?= $link['id'] ?></td>
                                <td><?= base_url($link['short_code']) ?></td>
                                <td><?= $link['long_url'] ?></td>
                                <td><?= $link['clicks'] ?></td>
                                <td><?= $link['remain_clicks'] ?></td>
                                <td><?= $link['created_at'] ?></td>
                                <td><a class="btn btn-primary" target="_blank"
                                    href="<?= base_url() ?>admin/history/<?= $link['short_code'] ?>">History</a></td>
                              </tr>
                        <?php endforeach; ?>
                          </tbody>
                        </table>


                      </div>

                    </div>
                  </div>
                </div> <!--row-->

          <?php } else if ($page_request == 'visit_history') { ?>
                  <div class="row">
                    <div class="col-md-12">
                      <div class="card  mb-3 clsBorder_Radius">
                        <div class="card-body clsBG_TRANS">
                          <h1 class="text-center">Visit History</h1>

                          <table id="example2" class="table table-bordered table-striped mt-4">
                            <thead class="table-dark">
                              <tr>
                                <th>URL</th>
                                <th>IP Address</th>
                                <th>Visit Time</th>
                                <th>Country</th>
                              </tr>
                            </thead>
                            <tbody>
                        <?php foreach ($visits as $visit): ?>
                                <tr>
                                  <td><?= base_url($visit['short_code']) ?></td>
                                  <td><?= $visit['ip_address'] ?></td>
                                  <td><?= $visit['visit_time'] ?></td>
                                  <td><?= $visit['country'] ?></td>
                                </tr>
                        <?php endforeach; ?>
                            </tbody>
                          </table>

                        </div>
                      </div>
                    </div>
                  </div>
          <?php } else if ($page_request == 'reports') { ?>
                    <div class="row">
                      <div class="col-md-12">
                        <div class="card  mb-3 clsBorder_Radius">
                          <div class="card-body clsBG_TRANS">
                            <h2 class="mb-4">Sales and Leads Stats</h2>
                            <div class="table-responsive">
                              <table class="table table-bordered table-striped">
                                <thead class="table-dark">
                                  <tr>
                                    <th>Metric</th>
                                    <th>YTD</th>
                                    <th>Last 30 Days</th>
                                    <th>Last 7 Days</th>
                                    <th>Last 24 Hours</th>
                                  </tr>
                                </thead>
                                <tbody>
                                  <tr>
                                    <td>Leads</td>
                                    <td><?= @$ct365d ?></td>
                                    <td><?= @$ct30d ?></td>
                                    <td><?= @$ct7d ?></td>
                                    <td><?= @$ct1d ?></td>
                                  </tr>
                                  <tr>
                                    <td>Total Transactions</td>
                                    <td><?= @$ct365 ?></td>
                                    <td><?= @$ct30 ?></td>
                                    <td><?= @$ct7 ?></td>
                                    <td><?= @$ct1 ?></td>
                                  </tr>
                                  <tr>
                                    <td>$25 Package Sales</td>
                                    <td><?= @$ct36525 ?></td>
                                    <td><?= @$ct3025 ?></td>
                                    <td><?= @$ct725 ?></td>
                                    <td><?= @$ct125 ?></td>
                                  </tr>
                                  <tr>
                                    <td>$100 Package Sales</td>
                                    <td><?= @$ct365100 ?></td>
                                    <td><?= @$ct30100 ?></td>
                                    <td><?= @$ct7100 ?></td>
                                    <td><?= @$ct1100 ?></td>
                                  </tr>
                                  <tr>
                                    <td>$500 Package Sales</td>
                                    <td><?= @$ct365500 ?></td>
                                    <td><?= @$ct30500 ?></td>
                                    <td><?= @$ct7500 ?></td>
                                    <td><?= @$ct1500 ?></td>
                                  </tr>
                                  <tr>
                                    <td>$1,000 Package Sales</td>
                                    <td><?= @$ct3651000 ?></td>
                                    <td><?= @$ct301000 ?></td>
                                    <td><?= @$ct71000 ?></td>
                                    <td><?= @$ct11000 ?></td>
                                  </tr>
                                  <tr>
                                    <td>$4,000 Package Sales</td>
                                    <td><?= @$ct3654000 ?></td>
                                    <td><?= @$ct304000 ?></td>
                                    <td><?= @$ct74000 ?></td>
                                    <td><?= @$ct14000 ?></td>
                                  </tr>
                                  <tr>
                                    <td>$8,000 Package Sales</td>
                                    <td>X</td>
                                    <td>X</td>
                                    <td>X</td>
                                    <td>X</td>
                                  </tr>
                                  <tr>
                                    <td>$299 AI Profit System Sales</td>
                                    <td><?= @$ct365AI ?></td>
                                    <td><?= @$ct30AI ?></td>
                                    <td><?= @$ct7AI ?></td>
                                    <td><?= @$ct1AI ?></td>
                                  </tr>
                                </tbody>
                              </table>
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
          <?php } else if ($page_request == 'reports_by_date_range') { ?>
                      <div class="row">
                        <div class="col-md-12">
                          <div class="card  mb-3 clsBorder_Radius">
                            <div class="card-body clsBG_TRANS">
                              <h2 class="mb-4">Sales and Leads Stats</h2>
                              <div class="container mt-5">
                                <h2 class="mb-4">Select Start and End Time</h2>
                                <form action="" method="post">
                                  <div class="row g-3">
                                    <div class="col-md-4">
                                      <label for="startTime" class="form-label">Start Date & Time</label>
                                      <input type="datetime-local" class="form-control" id="startTime" name="startTime">
                                    </div>
                                    <div class="col-md-4">
                                      <label for="endTime" class="form-label">End Date & Time</label>
                                      <input type="datetime-local" class="form-control" id="endTime" name="endTime">
                                    </div>
                                    <div class="col-md-4">

                                      <button type="submit" class="btn btn-primary">Submit</button>
                                    </div>
                                    <div class="col-md-4">
                                      <label for="range" class="form-label">Select Range</label>
                                      <select class="form-control" id="redirectSelect" name="range">
                                        <option value="">Custom</option>
                                        <option value="1">1 Day</option>
                                        <option value="7">1 Week</option>
                                        <option value="30">1 Month</option>
                                        <option value="365">1 Year</option>
                                      </select>
                                    </div>
                                  </div>
                                  <script>
                                    const selectElement = document.getElementById('redirectSelect');

                                    selectElement.addEventListener('change', () => {
                                      const selectedValue = selectElement.value;

                                      if (selectedValue) {
                                        // Redirect with selected value as a GET parameter
                                        window.location.href = `<?= base_url() ?>admin/reports_by_date_range?range=${selectedValue}`;
                                      }
                                    });
                                  </script>
                                </form>
                                <hr>
                              </div>
                              <div class="table-responsive">
                                <table class="table table-bordered table-striped">
                                  <thead class="table-dark">
                                    <tr>
                                      <th>Leads</th>
                                      <th>Paid</th>
                                      <th>$25 Package Sales</th>
                                      <th>$100 Package Sales</th>
                                      <th>$500 Package Sales</th>
                                      <th>$1000 Package Sales</th>
                                      <th>$4000 Package Sales</th>
                                      <th>$8000 Package Sales</th>
                                      <th>$299 AI Profit System Sales</th>

                                    </tr>
                                  </thead>
                                  <tbody>
                                    <tr>
                                      <td><?= @$activeUsersCount ?></td>
                                      <td><?= @$ct25 ?></td>
                                      <td><?= @$ct25 ?></td>
                                      <td><?= @$ct100 ?></td>
                                      <td><?= @$ct500 ?></td>
                                      <td><?= @$ct1000 ?></td>
                                      <td><?= @$ct4000 ?></td>
                                      <td><?= @$ct8000 ?></td>
                                      <td><?= @$ct299 ?></td>
                                    </tr>

                                  </tbody>
                                </table>
                              </div>
                              <div class="container mt-5">
                                <div class="row">
                                  <div class="col-md-6">
                            <?php

                            $labels = [
                              'Free Users' => $newusers - $activeUsersCount,
                              'Paid Users' => $activeUsersCount,

                            ];
                            ?>

                                    <div id="piechart1" style="width: 100%; height: 500px;"></div>

                                    <script type="text/javascript">
                                      // Load Google Charts
                                      google.charts.load('current', { 'packages': ['corechart'] });
                                      google.charts.setOnLoadCallback(drawChart);

                                      function drawChart() {
                                        var data = google.visualization.arrayToDataTable([
                                          ['Package', 'Sales'],
                                  <?php
                                  foreach ($labels as $label => $value) {
                                    echo "['$label', $value],";
                                  }
                                  ?>
                                        ]);

                                        var options = {
                                          title: 'Total Users <?= $newusers ?>',
                                          pieHole: 0.4,
                                        };

                                        var chart = new google.visualization.PieChart(document.getElementById('piechart1'));
                                        chart.draw(data, options);
                                      }
                                    </script>

                                  </div>
                                  <div class="col-md-6">
                                    <!--<h2 class="mb-4">Total Sales</h2>-->

                            <?php

                            $labels = [
                              '$25 Package Sales' => $ct25,
                              '$100 Package Sales' => $ct100,
                              '$500 Package Sales' => $ct500,
                              '$1000 Package Sales' => $ct1000,
                              '$4000 Package Sales' => $ct4000,
                              '$8000 Package Sales' => $ct8000,
                              'AI Profit Sales' => $ct299
                            ];
                            ?>

                                    <div id="piechart" style="width: 100%; height: 500px;"></div>

                                    <script type="text/javascript">
                                      // Load Google Charts
                                      google.charts.load('current', { 'packages': ['corechart'] });
                                      google.charts.setOnLoadCallback(drawChart);

                                      function drawChart() {
                                        var data = google.visualization.arrayToDataTable([
                                          ['Package', 'Sales'],
                                  <?php
                                  foreach ($labels as $label => $value) {
                                    echo "['$label', $value],";
                                  }
                                  ?>
                                        ]);

                                        var options = {
                                          title: 'Total Sales',
                                          pieHole: 0.4,
                                        };

                                        var chart = new google.visualization.PieChart(document.getElementById('piechart'));
                                        chart.draw(data, options);
                                      }
                                    </script>



                                  </div>
                                </div>

                              </div>
                            </div>
                          </div>
                        </div>
                      </div>
          <?php } else if ($page_request == 'purches_history') { ?>
                        <div class="card mb-3 clsBorder_Radius">
                          <div class="card-header">Purchase History for <b> <?= $_GET['username'] ?></b></div>
                          <table id="example1" class="table table-bordered table-striped dataTable dtr-inline" role="grid"
                            aria-describedby="example1_info">
                            <thead>
                              <th>TxnID</th>
                              <th>Date</th>

                              <th>details</th>
                              <th>amount</th>
                            </thead>
                            <tbody>
                  <?php foreach ($users as $user) { ?>
                                <tr role="row" class="odd">
                                  <td><?= $user->purTime ?></td>
                                  <td><?= date('m/d/Y H:i:s', $user->purTime) ?></td>

                                  <td><?= $user->details ?></td>
                                  <td><?= $user->amount ?></td>
                                </tr>
                  <?php } ?>
                            </tbody>

                          </table>

                          <hr>
                          <h3>Point History</h3>
                          <table id="example1x" class="table table-bordered table-striped dataTable dtr-inline" role="grid"
                            aria-describedby="example1_info">
                            <thead>
                              <th>ID</th>

                              <th>Details</th>
                              <th>Points</th>
                              <th>Time</th>
                            </thead>
                            <tbody>
                  <?php foreach ($points as $user) { ?>
                                <tr role="row" class="odd">
                                  <td><?= $user->insTIme ?></td>

                                  <td><?= $user->details ?></td>
                                  <td><?= $user->points ?></td>
                                  <td><?= date('m/d/Y H:i:s', $user->insTIme) ?></td>
                                </tr>
                  <?php } ?>
                            </tbody>

                          </table>
                        </div>
                      </div> <!--row-->
        <?php } else if ($page_request == 'free_report') { ?>
                        <div class="card mb-3 clsBorder_Radius">
                          <div class="card-header">Free Extended One Month Report </div>
                          <table id="example1" class="table table-bordered table-striped">
                            <thead>
                              <tr>
                                <th>TxnID</th>
                                <th>Date</th>
                                <th>userID</th>
                                <th>details</th>
                                <th>amount</th>
                              </tr>
                            </thead>
                            <tbody>
                <?php foreach ($purInfo as $row) { ?>
                                <tr role="row" class="odd">
                                  <td><?= $row['purTime'] ?></td>
                                  <td><?= date('m/d/Y H:i:s', $row['purTime']) ?></td>
                                  <td><?= $userModel->getUsername($row['userID']) ?></td>
                                  <td><?= $row['details'] ?></td>
                                  <td><?= $row['amount'] ?></td>
                                </tr>
                <?php } ?>
                            </tbody>
                          </table>
                        </div>
                      </div> <!--row-->
      <?php } else if ($page_request == 'transaction_list') { ?>
                        <div class="card mb-3 clsBorder_Radius">
                          <div class="card-header">Purchase History </div>

                          <div class="row">
                            <div class="col-sm-4">
                              <label for="minId">Min TxnID:</label>
                              <input type="number" id="minId" name="minId" class="form-control">
                            </div>
                            <div class="col-sm-4">
                              <label for="maxId">Max TxnID:</label>
                              <input type="number" id="maxId" name="maxId" class="form-control">
                            </div>
                            <div class="col-sm-4">
                              <button id="filterBtn">Filter</button>
                            </div>
                          </div>
                          <table id="example2" class="table table-bordered table-striped">
                            <thead>
                              <tr>
                                <th>TxnID</th>
                                <th>Date</th>
                                <th>userID</th>
                                <th>details</th>
                                <th>amount</th>
                                <th>User</th>
                              </tr>
                            </thead>
                            <tbody>
              <?php foreach ($purInfo as $row) { ?>
                                <tr role="row" class="odd">
                                  <td><?= $row['purTime'] ?></td>
                                  <td><?= date('m/d/Y H:i:s', $row['purTime']) ?></td>
                                  <td><?= $userModel->getUsername($row['userID']) ?></td>
                                  <td><?= $row['details'] ?></td>
                                  <td><?= $row['amount'] ?></td>
                                  <td><form method="post" action="<?= site_url('admin/users/' . (int) $row['userID'] . '/login-as') ?>">
                                      <?= csrf_field() ?><button class="dropdown-item" type="submit">Login As User</button>
                                    </form>
                                  </td>
                                </tr>
              <?php } ?>
                            </tbody>
                          </table>
                        </div>
                      </div> <!--row-->
    <?php } else if ($page_request == 'payments_recv') { ?>
                        <div class="card mb-3 clsBorder_Radius">
                          <div class="card-header">BTC RECVEED </div>

                          <table id="example2" class="table table-bordered table-striped">
                            <thead>
                              <tr>
                                <th>TxnID</th>
                                <th>Username</th>
                                <th>TXN</th>

                                <th>amount</th>
                                <th>Time</th>
                              </tr>
                            </thead>
                            <tbody>
            <?php foreach ($purInfo as $row) { //print_r($row);exit(0); ?>

                                <tr role="row" class="odd">
                                  <td><?= $row['utrID'] ?></td>
                                  <td><?= $userModel->getUsername($row['userID']) ?></td>
                                  <td><a target="_blank"
                                      href="https://www.blockchain.com/explorer/transactions/btc/<?= $row['txnID'] ?>"><?= $row['txnID'] ?></a>
                                  </td>

                                  <td><?= $row['amount'] ?></td>
                                  <td><?= date('m/d/Y H:i:s', $row['insTime']) ?></td>
                                </tr>
            <?php } ?>
                            </tbody>
                          </table>
                        </div>
                      </div> <!--row-->
  <?php } else if ($page_request == 'cc_payments') { ?>
                        <div class="card mb-3 clsBorder_Radius">
                          <div class="card-header">Commissions </div>
                          <table id="example1" class="table table-bordered table-striped">
                            <thead>
                              <tr>
                                <th>TxnID</th>
                                <th>Date</th>
                                <th>userID</th>
                                <th>details</th>
                                <th>Amount Paid</th>
                                <th>amount</th>
                              </tr>
                            </thead>
                            <tbody>
          <?php foreach ($purInfo as $row) { ?>
                                <tr role="row" class="odd">
                                  <td><?= $row['instTIme'] ?></td>
                                  <td><?= date('m/d/Y H:i:s', $row['instTIme']) ?></td>
                                  <td><?= $userModel->getUsername($row['userID']) ?></td>
                                  <td><?= $row['details'] ?></td>
                                  <td>$<?= $row['matrix'] ?></td>
                                  <td>$<?= $row['amount'] ?></td>
                                </tr>
          <?php } ?>
                            </tbody>
                          </table>
                        </div>
                        </div> <!--row-->
  <?php } else if ($page_request == 'users') { ?>

                          <div class="row">
                            <div class="col-md-12">
                              <div class="card mb-3 clsBorder_Radius">
                                <div class="card-header">All User <?php if (isset($_GET['act'])) {
                                  echo $_GET['act'];
                                } ?></div>
                                <div class="table-responsive">
                                  <table id="example1" class="table table-bordered table-striped dataTable dtr-inline" role="grid"
                                    aria-describedby="example1_info">
                                    <thead>
                                      <th>userID</th>
                                      <th>UserInfo</th>
                                      <th>Active/Inactive</th>

                                      <th>Action</th>
                                    </thead>
                                    <tbody>
                <?php foreach ($users as $user) { ?>
                                        <tr role="row" class="odd">
                                          <td><?= $user['userID'] ?></td>
                                          <td tabindex="0" class="sorting_1"><?= $user['username'] ?><br><?= $user['firstname'] ?>
                      <?= $user['lastname'] ?><br><?= $user['email'] ?><br>REF:<?= $user['refID'] ?>
                                          </td>
                                          <td>
                      <?php if (($user['marketing_plan'] ?? 0) > 0) {
                        echo '<button class="btn btn-success btn-sm">Active</button>';
                      } else {
                        echo '<button class="btn btn-danger btn-sm">InActive</button>';
                      } ?>
                                          </td>


                                          <td>
                                            <div class="dropdown">
                                              <button class="btn btn-info dropdown-toggle" id="<?= $user['userID'] ?>" type="button"
                                                data-bs-toggle="dropdown">
                                                Action
                                              </button>
                                              <ul class="dropdown-menu">
                                                <li><a class="dropdown-item"
                                                    href="<?= base_url() ?>admin/all-users/<?= $user['userID'] ?>">View / Edit User</a></li>
                                                <li><a class="dropdown-item"
                                                    href="<?= base_url() ?>admin/transactions?user_id=<?= $user['userID'] ?>">View Transactions</a></li>
                                                <li><form method="post" action="<?= base_url() ?>admin/users/<?= $user['userID'] ?>/login-as" class="d-inline"><?= csrf_field() ?><button type="submit" class="dropdown-item"
                                                    >Login As User</button></form></li>
                                              </ul>
                                            </div>
                                          </td>
                                        </tr>
                <?php } ?>
                                    </tbody>
                                    <tfoot>
                                    </tfoot>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div> <!--row-->

  <?php } else if ($page_request == 'view_user') { ?>
                            <div class="row">
                              <div class="col-md-12">
        <?php if (session()->getFlashdata('success')): ?>
                                  <div class="alert alert-success">
            <?= session()->getFlashdata('success') ?>
                                  </div>
        <?php endif; ?>
        <?php if (session()->getFlashdata('warning')): ?>
            <div class="alert alert-warning">
            <?= session()->getFlashdata('warning') ?>
            </div>
        <?php endif; ?>
        <?php if (session()->getFlashdata('error')): ?>
                                  <div class="alert alert-danger">
            <?= session()->getFlashdata('error') ?>
                                  </div>
        <?php endif; ?>
                              </div>
                              <div class="col-md-6">
                                <!-- general form elements -->
                                <div class="card card-primary">
                                  <div class="card-header">
                                    <h3 class="card-title">Edit User</h3>
                                  </div>
                                  <!-- /.card-header -->
                                  <!-- form start -->
                                  <form role="form" action="" method="post">
            <?php foreach ($users as $user) { ?>
                                      <div class="card-body">
                                        <div style="color:red;" class="form-group">

                                        </div>
                                        <div class="form-group">
                                          <label for="exampleInputEmail1">First Name</label>
                                          <input type="text" class="form-control" value="<?= $user->firstname ?>" name="firstname"
                                            id="exampleInputEmail12" placeholder="Enter email">
                                        </div>
                                        <div class="form-group">
                                          <label for="exampleInputEmail1">Last Name</label>
                                          <input type="text" class="form-control" value="<?= $user->lastname ?>" name="lastname"
                                            id="exampleInputEmail13" placeholder="Enter email">
                                        </div>
                                        <div class="form-group">
                                          <label for="exampleInputPassword2">Email</label>
                                          <input type="text" class="form-control" value="<?= $user->email ?>" id="exampleInputPassword3"
                                            placeholder="" readonly>
                                        </div>
                                        <div class="form-group">
                                          <label for="exampleInputEmail1">agent_id</label>
                                          <input type="text" class="form-control" value="<?= $user->agent_id ?>" name="agent_id"
                                            id="exampleInputEmail12" placeholder="Enter agent_id">
                                        </div>
                                        <div class="form-group">
                                          <label for="exampleInputEmail1">phone_id</label>
                                          <input type="text" class="form-control" value="<?= $user->phone_id ?>" name="phone_id"
                                            id="exampleInputEmail13" placeholder="Enter phone_id">
                                        </div>
                                      </div>
                                      <!-- /.card-body -->
            <?php } ?>
                                    <div class="card-footer">
                                      <input type="submit" class="btn btn-primary" name="update_profile" value="Submit">
                                    </div>
                                  </form>
                                </div>
                                <!-- /.card -->
                              </div>
      <?php if (@session()->get('adminUsername') == 'david' || @session()->get('adminUsername') == 'ram' || @session()->get('adminUsername') == 'Maryo' || @session()->get('adminUsername') == 'Lesliew' || @session()->get('adminUsername') == 'natasha') { ?>
                                <div class="col-md-6" action="" method="post" style="">
                                  <!-- general form elements -->
                                  <div class="card card-primary">
                                    <div class="card-header">
                                      <h3 class="card-title">Change BTC Wallet</h3>
                                    </div>
                                    <!-- /.card-header -->
                                    <!-- form start -->
                                    <form role="form" action="" method="post">
              <?php foreach ($users as $user) { ?>
                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Current Wallet</label>
                                            <input type="text" class="form-control" value="<?= $user->bta_own ?>" id="exampleInputEmail1d3" required>
                                          </div>
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">New Wallet</label>
                                            <input type="text" class="form-control" name="new_bta" id="exampleInputEmail1d3"
                                              placeholder="Enter New Wallet" required>
                                          </div>

                                        </div>
                                        <!-- /.card-body -->
              <?php } ?>
                                      <div class="card-footer">
                                        <input type="submit" class="btn btn-primary" name="update_bta" value="Submit">
                                      </div>
                                    </form>
                                  </div>
                                  <!-- /.card -->
                                </div>

                                <div class="col-md-6" action="" method="post" style="">
                                  <!-- general form elements -->
                                  <div class="card card-primary">
                                    <div class="card-header">
                                      <h3 class="card-title">Change Email</h3>
                                    </div>
                                    <!-- /.card-header -->
                                    <!-- form start -->
                                    <form role="form" action="" method="post">
              <?php foreach ($users as $user) { ?>
                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Current Email</label>
                                            <input type="text" class="form-control" value="<?= $user->email ?>" id="exampleInputEmail1d3" required>
                                          </div>
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">New Email</label>
                                            <input type="text" class="form-control" name="new_email" id="exampleInputEmail1d3"
                                              placeholder="Enter New Wallet" required>
                                          </div>

                                        </div>
                                        <!-- /.card-body -->
              <?php } ?>
                                      <div class="card-footer">
                                        <input type="submit" class="btn btn-primary" name="update_email" value="Submit">
                                      </div>
                                    </form>
                                  </div>
                                  <!-- /.card -->
                                </div>

        <?php if (@session()->get('adminUsername') == 'ram' || @session()->get('adminUsername') == 'nikhil') { ?>
                                  <div class="col-md-6" action="" method="post" style="">
                                    <!-- general form elements -->
                                    <div class="card card-primary">
                                      <div class="card-header">
                                        <h3 class="card-title">Change Sponsor</h3>
                                      </div>
                                      <!-- /.card-header -->
                                      <!-- form start -->
                                      <form role="form" action="" method="post">
                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Change Sponsor To</label>
                                            <input type="text" class="form-control" name="sponsor" id="exampleInputEmail1d3" value="bitcoinking"
                                              readonly>
                                          </div>

                                        </div>

                                        <div class="card-footer">
                                          <input type="submit" class="btn btn-primary" name="update_sp" value="Change Sponsor">
                                        </div>
                                      </form>
                                    </div>
                                    <!-- /.card -->
                                  </div>
        <?php } ?>


        <?php if (@session()->get('adminUsername') == 'david' || @session()->get('adminUsername') == 'ram' || @session()->get('adminUsername') == 'Lesliew' || @session()->get('adminUsername') == 'natasha') { ?>

                                  <div class="col-md-6" action="" method="post" style="">
                                    <!-- general form elements -->
                                    <div class="card card-primary">
                                      <div class="card-header">
                                        <h3 class="card-title">Login Details</h3>
                                      </div>
                                      <!-- /.card-header -->
                                      <!-- form start -->

              <?php foreach ($users as $user) { ?>
                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Username</label>
                                            <input type="text" readonly class="form-control" value="<?= $user->username ?>" id="exampleInputEmail1d3"
                                              required>
                                          </div>

                                        </div>
                                        <!-- /.card-body -->
              <?php } ?>





                                    </div>
                                    <!-- /.card -->
                                  </div>
        <?php } ?>


                                <div class="col-md-6" style="">
                                  <!-- general form elements -->
                                  <div class="card card-primary">
                                    <div class="card-header">
                                      <h3 class="card-title">Create GHL Account</h3>
                                    </div>
                                    <!-- /.card-header -->
                                    <!-- form start -->
                                    <form role="form" action="" method="post">

              <?php foreach ($users as $user) { ?>
                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Username</label>
                                            <input type="text" readonly class="form-control" value="<?= $user->username ?>" id="exampleInputEmail1d3"
                                              required>
                                          </div>

                                        </div>
                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">GHL UserID</label>
                                            <input type="text" readonly class="form-control" value="<?= $user->ghluserID ?>" id="exampleInputEmail1d3"
                                              required>
                                          </div>

                                        </div>
                                        <!-- /.card-body -->
              <?php } ?>

                                      <div class="card-footer">
                                        <input type="submit" class="btn btn-primary" name="create_ghl" value="Submit">
                                      </div>

                                    </form>


                                  </div>
                                  <!-- /.card -->
                                </div>


                                <div class="col-md-6" style="">
                                  <!-- general form elements -->
                                  <div class="card card-primary">
                                    <div class="card-header">
                                      <h3 class="card-title">Add AI link</h3>
                                    </div>
                                    <!-- /.card-header -->
                                    <!-- form start -->
                                    <form role="form" action="" method="post">




                                      <div class="card-body">
                                        <div class="form-group">
                                          <label for="exampleInputEmail1">AI link</label>
                                          <input type="text" name="ai_link" class="form-control" value="<?= $user->ai_link ?>"
                                            id="exampleInputEmail1d3" required>
                                        </div>

                                      </div>




                                      <div class="card-footer">
                                        <input type="submit" class="btn btn-primary" name="update_ai_link" value="Submit">
                                      </div>

                                    </form>


                                  </div>
                                  <!-- /.card -->
                                </div>


        <?php if (@session()->get('adminUsername') == 'david' || @session()->get('adminUsername') == 'ram' || @session()->get('adminUsername') == 'Lesliew' || @session()->get('adminUsername') == 'nikhil') { ?>
                                  <div class="col-md-6" action="" method="post" style="">
                                    <!-- general form elements -->
                                    <div class="card card-primary">
                                      <div class="card-header">
                                        <h3 class="card-title">Package Information</h3>
                                      </div>
                                      <!-- /.card-header -->
                                      <!-- form start -->
                                      <form role="form" action="" method="post">
                <?php foreach ($users as $user) { ?>
                                          <div class="card-body">
                                            <div class="form-group">
                                              <label for="packageSelect">Select Package to Activate</label>
                                              <select name="package_to_activate" class="form-control" id="packageSelect" required>
                        <?php if ($user->package10 != 1): ?>
                                                  <option value="10">Package 10</option>
                        <?php endif; ?>
                        <?php if ($user->package25 != 1): ?>
                                                  <option value="25">Package 25</option>
                        <?php endif; ?>
                        <?php if ($user->package100 != 1): ?>
                                                  <option value="100">Package 100</option>
                        <?php endif; ?>
                        <?php if ($user->package500 != 1): ?>
                                                  <option value="500">Package 500</option>
                        <?php endif; ?>
                        <?php if ($user->package1000 != 1): ?>
                                                  <option value="1000">Package 1000</option>
                        <?php endif; ?>
                        <?php if ($user->package4000 != 1): ?>
                                                  <option value="4000">Package 4000</option>
                        <?php endif; ?>
                        <?php if ($user->package8000 != 1): ?>
                                                  <option value="8000">Package 8000</option>
                        <?php endif; ?>
                                              </select>
                                            </div>
                                            <div class="form-group">
                                              <label for="exampleInputEmail1">Transaction Hash</label>
                                              <input type="text" class="form-control" name="txnhash" id="exampleInputEmail1d3" required>
                                            </div>
                                          </div>
                <?php } ?>
                                        <div class="card-footer">
                                          <input type="submit" class="btn btn-success" name="activate_package" value="Activate">
                                        </div>
                                      </form>
                                    </div>
                                    <!-- /.card -->
                                  </div>



        <?php } ?>

        <?php if (@session()->get('adminUsername') == 'david' || @session()->get('adminUsername') == 'ram' || @session()->get('adminUsername') == 'Lesliew' || @session()->get('adminUsername') == 'nikhil') { ?>
                                  <div class="col-md-6" style="">
                                    <!-- general form elements -->
                                    <div class="card card-primary">
                                      <div class="card-header">
                                        <h3 class="card-title">Reset Google Auth</h3>
                                      </div>
                                      <!-- /.card-header -->
                                      <!-- form start -->
                                      <form role="form" action="" method="post">




                                        <div class="card-body">
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Google Auth</label>
                                            <input type="text" name="gauth" class="form-control" value="<?= $user->secret_key ?>"
                                              id="exampleInputEmail1d3" required>
                                          </div>

                                        </div>




                                        <div class="card-footer">
                                          <input type="submit" class="btn btn-primary" name="update_gauth" value="Submit">
                                        </div>

                                      </form>


                                    </div>
                                    <!-- /.card -->
                                  </div>

        <?php } ?>

                                <!--<div class="col-md-6" action="" method="post">-->
                                <!-- general form elements -->
                                <!--   <div class="card card-primary">-->
                                <!--      <div class="card-header">-->
                                <!--         <h3 class="card-title">Change Password</h3>-->
                                <!--      </div>-->
                                <!-- /.card-header -->
                                <!-- form start -->
                                <!--      <form role="form" action="" method="post">-->
                                <!--         <?php foreach ($users as $user) { ?>-->
                                  <!--         <div class="card-body">-->
                                  <!--            <div class="form-group">-->
                                  <!--               <label for="exampleInputPassword1">Current Password</label>-->
                                  <!--               <div class="input-group">-->
                                  <!--                  <input type="password" class="form-control" value="" id="exampleInputPassword1" placeholder="" readonly>-->
                                  <!--                  <div class="input-group-append">-->
                                  <!--                     <button class="btn btn-outline-secondary" type="button" id="togglePasswordButton">Show</button>-->
                                  <!--                  </div>-->
                                  <!--               </div>-->
                                  <!--            </div>-->
                                  <!--            <script>-->
                                  <!--               document.addEventListener('DOMContentLoaded', (event) => {-->
                                  <!--                   var passwordInput = document.getElementById('exampleInputPassword1');-->
                                  <!--                   var passwordButton = document.getElementById('togglePasswordButton');-->

                                  <!--                   passwordButton.addEventListener('click', function() {-->
                                  <!--                       if (passwordInput.type === 'password') {-->
                                  <!--                           passwordInput.type = 'text';-->
                                  <!--                           passwordButton.textContent = 'Hide';-->
                                  <!--                       } else {-->
                                  <!--                           passwordInput.type = 'password';-->
                                  <!--                           passwordButton.textContent = 'Show';-->
                                  <!--                       }-->
                                  <!--                   });-->
                                  <!--               });-->
                                  <!--            </script>-->
                                  <!--            <div class="form-group">-->
                                  <!--               <label for="exampleInputEmail1">New Password</label>-->
                                  <!--               <input type="text" class="form-control" name="new_password" id="exampleInputEmail1d3" placeholder="Enter New Password" required>-->
                                  <!--            </div>-->
                                  <!--         </div>-->
                                  <!-- /.card-body -->
                                  <!--         <?php } ?>-->
                                <!--         <div class="card-footer">-->
                                <!--            <input type="submit" class="btn btn-primary" name="update_password" value="Submit">-->
                                <!--         </div>-->
                                <!--      </form>-->
                                <!--   </div>-->
                                <!-- /.card -->
                                <!--</div>-->
      <?php } ?>

                            </div>
  <?php } else if ($page_request == 'load_tree') { //print_r($users); ?>
                              <div class="row">
                                <div class="col-md-12">
                                  <div class="col-md-6">
                                    <div class="card card-primary">
                                      <div class="card-header">
                                        <div class="row">
                                          <div class="col-md-6">
                                            <h3 class="card-title">Referrals </h3>
                                          </div>
                                          <div class="col-md-6">
                                            <small><svg width="20" height="20">
                                                <rect width="20" height="20" style="fill:#ff4801;stroke-width:3;stroke:rgb(0,0,0)" />
                                              </svg> Paid Active User</small>
                                          </div>
                                        </div>
                                        <ul>
                                          <li>
                                            <p><b
                                                style="padding:5px;color:white;background:#822a1a;border-radius:8px;border:1px solid black"><?= $username ?></b>
                                            </p>
                                          </li>

                                          <ul style="padding-top:5px;" id="<?= $username ?>">
                                          </ul>
                                        </ul>
                                      </div>
                                    </div>
                                  </div>
                                </div>
                              </div> <!--row-->
                              <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js"
                                integrity="sha512-v2CJ7UaYy4JwqLDIrZUI/4hqeoQieOmAZNXBeQyjo21dadnwR+8ZaIJVT8EE2iyI61OV8e6M8PP2/4hpQINQ/g=="
                                crossorigin="anonymous" referrerpolicy="no-referrer"></script>
                              <script>
                                loadtree('<?= $username ?>', '<?= $userID ?>', 1);
                                function loadtree(idx, userID, ls) {
                                  $(document).ready(function () {
                                    console.log(idx);  // Check if `id` is a valid string here
                                    // Dynamically build the URL with the userID parameter
                                    var url = '<?php echo base_url(); ?>admin/load_tree?userID=' + userID + '&ls=' + ls;
                                    // Perform the GET request to fetch the HTML
                                    $.get(url, function (data) {
                                      console.log(url); // Log the received HTML to check what it is
                                      // $('#' + idx).html(data);
                                      document.getElementById(idx).innerHTML = data;
                                    });
                                  });
                                }
                              </script>




  <?php } else if ($page_request == 'set_popup') { ?>
                                <div class="row">
                                  <div class="col-md-12">
        <?php if (session()->getFlashdata('success')): ?>
                                      <div class="alert alert-success">
            <?= session()->getFlashdata('success') ?>
                                      </div>
        <?php endif; ?>
        <?php if (session()->getFlashdata('warning')): ?>
            <div class="alert alert-warning">
            <?= session()->getFlashdata('warning') ?>
            </div>
        <?php endif; ?>
        <?php if (session()->getFlashdata('error')): ?>
                                      <div class="alert alert-danger">
            <?= session()->getFlashdata('error') ?>
                                      </div>
        <?php endif; ?>
                                  </div>
                                  <div class="col-md-8">
                                    <!-- general form elements -->
                                    <div class="card card-primary">
                                      <div class="card-header">
                                        <h3 class="card-title">Update Popup Content</h3>
                                      </div>
                                      <!-- /.card-header -->
                                      <!-- form start -->
                                      <form role="form" action="" method="post">
                                        <div class="card-body">
                                          <div class="form-group">
                                            <!--<script src="https://cdn.ckeditor.com/ckeditor5/34.2.0/classic/ckeditor.js"></script>-->
                                            <script src="https://cdn.ckeditor.com/4.11.1/standard/ckeditor.js"></script>
                                            <label for="exampleInputEmail1">Message</label>
                                            <textarea name="message" id="editor" class="form-control" id="exampleTextarea"
                                              rows="3"><?= @$adminPopupInfo['message'] ?></textarea>
                                          </div>
                                          <div class="form-group">
                                            <label for="exampleInputEmail1">Select Status</label>
                                            <select name="enable" class="form-control">
                                              <option>---Select---</option>
                                              <option value="0" <?php if (@$adminPopupInfo['enable'] == 0) {
                                                echo "selected='selected'";
                                              } ?>>Disable
                                              </option>
                                              <option value="1" <?php if (@$adminPopupInfo['enable'] == 1) {
                                                echo "selected='selected'";
                                              } ?>>Enable
                                              </option>
                                            </select>
                                          </div>
                                        </div>
                                        <div class="card-footer">
                                          <input type="submit" class="btn btn-primary" name="update_profile" value="Submit">
                                        </div>
                                      </form>
                                      <script>
                                        // ClassicEditor.create(document.querySelector('#editor')).then(editor => { console.log(editor); }).catch(error => { console.error(error); });
                                        window.onload = function () { CKEDITOR.replace('message'); };
                                      </script>
                                    </div>
                                    <!-- /.card -->
                                  </div>
                                </div>

  <?php } else { ?>
    <!-- unknown page_request: nothing to render -->
  <?php } ?>
  </div>
  </div>

  <script>
    // JavaScript to auto-fill the end date based on the range
    const startDateInput = document.getElementById('startTime');
    const endDateInput = document.getElementById('endTime');
    const rangeSelect = document.getElementById('range');

    rangeSelect.addEventListener('change', () => {
      const startDate = new Date(startDateInput.value);//alert(startDate);
      if (isNaN(startDate)) return; // Exit if start date is not set

      switch (rangeSelect.value) {
        case '1day':
          startDate.setDate(startDate.getDate() - 1);
          break;
        case 'week':
          startDate.setDate(startDate.getDate() - 7);
          break;
        case 'month':
          startDate.setMonth(startDate.getMonth() - 1);
          break;
        case 'year':
          startDate.setFullYear(startDate.getFullYear() - 1);
          break;
        default:
          return;
      }

      endDateInput.value = startDate.toISOString().split('T')[0]; // Format as YYYY-MM-DD
    });
  </script>
  <script>
    $(document).ready(function () {
      $('#example1').DataTable({
        order: [[0, 'desc']],
        dom: 'Bfrtip',  // Defines the DataTable controls and Buttons
        buttons: [
          'csvHtml5'   // Adds CSV Export button
        ]
      });
    });
  </script>
  <script>
    $(document).ready(function () {
      // Initialize DataTable with export button
      var table = $('#example2').DataTable({
        order: [[0, 'desc']], // Order by ID in descending order
        dom: 'Bfrtip',  // Controls and Buttons layout
        buttons: [
          'csvHtml5'   // Adds CSV export button
        ]
      });
      var table = $('#example1x').DataTable({
        order: [[0, 'desc']], // Order by ID in descending order
        dom: 'Bfrtip',  // Controls and Buttons layout
        buttons: [
          'csvHtml5'   // Adds CSV export button
        ]
      });

      // Function to filter the table by ID range
      function filterByIdRange(minId, maxId) {
        $.fn.dataTable.ext.search.push(
          function (settings, data, dataIndex) {
            var id = parseInt(data[0], 10); // The ID is in the first column (index 0)
            return id >= minId && id <= maxId;
          }
        );

        table.draw(); // Redraw the table after applying the filter
      }

      // Clear any existing filters
      function clearFilter() {
        $.fn.dataTable.ext.search.length = 0; // Reset all custom filters
        table.draw(); // Redraw the table with no filters
      }

      // Event listener for the filter button
      $('#filterBtn').on('click', function () {
        var minId = parseInt($('#minId').val(), 10);
        var maxId = parseInt($('#maxId').val(), 10);

        // If both min and max IDs are entered, apply the filter
        if (!isNaN(minId) && !isNaN(maxId)) {
          filterByIdRange(minId, maxId);
        } else {
          // If either is not a number, clear the filter
          clearFilter();
        }
      });

      // Optional: Clear the filter when the user presses "Enter" in the input fields
      $('#minId, #maxId').on('keydown', function (e) {
        if (e.key === 'Enter') {
          $('#filterBtn').click();
        }
      });
    });
  </script>
<?php include __DIR__ . '/_layout_bottom.php'; ?>